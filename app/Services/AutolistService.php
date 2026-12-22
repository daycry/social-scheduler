<?php

namespace App\Services;

use App\Enums\Audience;
use App\Enums\ContentType;
use App\Enums\PostStatus;
use App\Exceptions\PostValidationException;
use App\Models\Autolist;
use App\Models\AutolistItem;
use App\Models\AutolistSlot;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostTemplate;
use App\Models\SocialAccount;
use App\Models\User;
use App\Notifications\AutolistGenerationFailed;
use App\Services\Media\UnsafeUrlException;
use App\Services\Media\UrlGuard;
use App\Services\Rss\RssException;
use App\Services\Rss\RssFetcher;
use App\Services\Rss\RssText;
use App\Support\Ownership;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Autolistas (PA-09): una cola de contenido (plantillas de la Biblioteca o texto + media) y franjas semanales
 * (dia ISO + hora en la zona de la marca). `generate()` crea PUBLICACIONES PROGRAMADAS de los proximos dias con
 * `PostService` (misma validacion de media y de cuentas que el compositor) y es idempotente: cada franja se
 * reserva en `autolist_slots` (unica por lista + instante UTC) antes de crear la publicacion.
 * Una lista puede tener un feed RSS/Atom como origen (T-88): cada generacion lo sondea y anade a la cola las entradas nuevas.
 */
class AutolistService
{
    public const MAX_PER_USER = 20;

    public const MAX_SLOTS = 28;

    public const MAX_ITEMS = 200;

    /** Reglas de la URL del feed (la validacion de red la hace UrlGuard al guardarla). */
    public const RSS_URL_RULES = ['nullable', 'string', 'url:http,https', 'max:2048'];

    /** Franjas omitidas que se muestran en la pagina de la lista, y durante cuantos dias desde su hora. */
    private const SKIPPED_VISIBLE = 5;

    private const SKIPPED_VISIBLE_DAYS = 7;

    /** Dias durante los que un motivo de franja omitida ya avisado no se repite. */
    private const NOTICE_DAYS = 30;

    /** Margen minimo (min) entre ahora y una franja generada. */
    private const LEAD_MINUTES = 5;

    public function __construct(private readonly PostService $posts, private readonly MediaValidator $mediaValidator) {}

    /**
     * Reglas de validacion del alta (sin la marca): las comparten la web y el MCP.
     *
     * @return array<string, mixed>
     */
    public static function createRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'recycle' => ['boolean'],
            'rss_url' => self::RSS_URL_RULES,
            'targets' => ['required', 'array', 'min:1', 'max:20'],
            'targets.*.account_id' => ['required', 'integer'],
            'targets.*.content_type' => ['required', 'string'],
            'slots' => ['required', 'array', 'min:1', 'max:'.self::MAX_SLOTS],
            'slots.*.day' => ['required', 'integer', 'between:1,7'],
            'slots.*.time' => ['required', 'date_format:H:i'],
        ];
    }

    /**
     * Reglas de validacion de un elemento de la cola: las comparten la web y el MCP.
     *
     * @return array<string, mixed>
     */
    public static function itemRules(): array
    {
        return [
            'post_template_id' => ['nullable', 'integer'],
            'text' => ['nullable', 'string', 'max:10000'],
            'media' => ['nullable', 'array', 'max:10'],
            'media.*' => ['integer'],
        ];
    }

    /**
     * Autolistas del usuario por nombre (opcionalmente de una marca), con su cola cargada. Las que solo publican en redes que esa audiencia
     * no ve se descartan en la consulta, para que las paginas salgan completas; hay `MAX_PER_USER` como mucho.
     *
     * @return Builder<Autolist>
     */
    public function query(User $user, ?int $brandId = null, Audience $audience = Audience::Web): Builder
    {
        $hidden = $audience === Audience::Web ? [] : Autolist::ownedBy($user->id)->get(['id', 'targets'])
            ->reject(fn (Autolist $l) => $audience->seesAny(ExternalAccess::networksOf($l->targets)))->modelKeys();

        return Autolist::ownedBy($user->id)->whereNotIn('id', $hidden)->when($brandId, fn (Builder $q) => $q->where('brand_id', $brandId))
            ->with(['brand:id,uuid', 'items.template:id,name,text'])->orderBy('name')->orderBy('id');
    }

    /**
     * Representacion unica de una autolista y su cola para la web y el MCP.
     *
     * @return array<string, mixed>
     */
    public function present(Autolist $l, Audience $audience = Audience::Web): array
    {
        $l->loadMissing(['brand:id,uuid', 'items.template:id,name,text']);
        $next = $this->following($l, $l->items->reject(fn (AutolistItem $i) => $i->isEmpty()));
        $targets = array_values(array_filter($l->targets, fn (array $t) => $audience->hiddenAmong(ExternalAccess::networksOf([$t])) === []));
        $webOnly = $audience->hiddenAmong(ExternalAccess::networksOf($l->targets));
        $targetUuids = SocialAccount::ownedBy($l->user_id)->where('brand_id', $l->brand_id)
            ->whereIn('id', array_column($targets, 'account_id'))->pluck('uuid', 'id');

        return [
            'id' => $l->uuid,
            'brand_id' => $l->brand?->uuid,
            'name' => $l->name,
            'active' => $l->active,
            'recycle' => $l->recycle,
            'slots' => $l->slots,
            'targets' => array_map(fn ($target) => ['account_id' => $targetUuids[$target['account_id']] ?? null] + $target, $targets),
            'next_item_id' => $next?->uuid,
            'last_generated_at' => $l->last_generated_at?->toIso8601String(),
            'rss_url' => $l->rss_url,
            'rss_checked_at' => $l->rss_checked_at?->toIso8601String(),
            'rss_error' => $l->rss_error,
            // Los motivos pueden ser de una red que esa audiencia no ve.
            'last_error' => $webOnly === [] ? $l->last_error : null,
            'skipped' => $webOnly !== [] ? [] : AutolistSlot::withoutUserScope()->where('autolist_id', $l->id)->whereNotNull('skipped_reason')
                ->where('slot_at', '>=', now()->subDays(self::SKIPPED_VISIBLE_DAYS))->orderByDesc('slot_at')->limit(self::SKIPPED_VISIBLE)->get()
                ->map(fn (AutolistSlot $s) => ['at' => $s->slot_at->toIso8601String(), 'reason' => $s->skipped_reason])->all(),
            'items' => $l->items->map(fn (AutolistItem $i) => [
                'id' => $i->uuid,
                'label' => $i->template?->name ?? mb_substr((string) $i->text, 0, 80),
                'is_template' => $i->post_template_id !== null,
                'times_used' => $i->times_used,
            ])->values()->all(),
        ] + ($webOnly === [] ? [] : ['web_only_networks' => $webOnly]);
    }

    /**
     * Activa o pausa la lista, cambia el reciclado o el feed RSS (null lo quita). @param array{active?: bool, recycle?: bool, rss_url?: ?string} $data
     *
     * @throws PostValidationException
     */
    public function update(Autolist $autolist, array $data): Autolist
    {
        if (array_key_exists('rss_url', $data)) {
            $url = $this->normalizeFeedUrl($data['rss_url']);
            if ($url !== $autolist->rss_url) {
                $data['rss_url'] = $url;
                $data += ['rss_checked_at' => null, 'rss_error' => null]; // otro feed: el estado del sondeo anterior ya no vale
            } else {
                unset($data['rss_url']);
            }
        }
        $autolist->forceFill($data)->save();

        return $autolist;
    }

    public function delete(Autolist $autolist): void
    {
        $autolist->delete();
    }

    /** Quita un elemento de la cola de la lista (404 si no es de esa lista). */
    public function removeItem(Autolist $autolist, int $itemId): void
    {
        AutolistItem::withoutUserScope()->where('autolist_id', $autolist->id)->findOrFail($itemId)->delete();
    }

    /**
     * @param  list<array<string, mixed>>  $targets  [{account_id, content_type}]
     * @param  list<array<string, mixed>>  $slots  [{day, time}]
     */
    public function create(User $user, Brand $brand, string $name, array $targets, array $slots, bool $recycle = false, ?string $rssUrl = null): Autolist
    {
        if (! Ownership::matches($brand, $user)) {
            throw new PostValidationException(['brand' => ['La marca no pertenece al usuario.']]);
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) {
            throw new PostValidationException(['name' => ['El nombre es obligatorio (máximo 120 caracteres).']]);
        }
        if (Autolist::ownedBy($user->id)->count() >= self::MAX_PER_USER) {
            throw new PostValidationException(['name' => ['Has alcanzado el máximo de autolistas.']]);
        }

        $autolist = new Autolist([
            'name' => $name, 'active' => true, 'recycle' => $recycle, 'rss_url' => $this->normalizeFeedUrl($rssUrl),
            'targets' => $this->normalizeTargets($user, $brand, $targets), 'slots' => $this->normalizeSlots($slots), 'cursor' => 0,
        ]);
        $autolist->user_id = $user->id;
        $autolist->brand_id = $brand->id;
        $autolist->save();

        return $autolist;
    }

    /**
     * Anade a la cola una plantilla de la Biblioteca o un texto con media (del usuario).
     *
     * @param  list<int|string>  $mediaIds
     */
    public function addItem(User $user, Autolist $autolist, ?int $templateId, ?string $text, array $mediaIds = []): AutolistItem
    {
        if (! Ownership::matches($autolist, $user)) {
            throw new PostValidationException(['autolist' => ['La autolista no pertenece al usuario.']]);
        }
        if (AutolistItem::withoutUserScope()->where('autolist_id', $autolist->id)->count() >= self::MAX_ITEMS) {
            throw new PostValidationException(['item' => ['La cola alcanzó el máximo de elementos.']]);
        }

        $media = [];
        if ($templateId !== null) {
            $exists = PostTemplate::ownedBy($user->id)->where('brand_id', $autolist->brand_id)->whereKey($templateId)->exists();
            if (! $exists) {
                throw new PostValidationException(['post_template_id' => ['La plantilla no existe en esta marca.']]);
            }
        } else {
            $text = $text !== null ? trim($text) : null;
            $ids = array_values(array_unique(array_map('intval', $mediaIds)));
            $owned = $ids === [] ? collect() : MediaAsset::ownedBy($user->id)->whereIn('id', $ids)->get();
            if ($owned->count() !== count($ids)) {
                throw new PostValidationException(['media' => ['Algún archivo no existe.']]);
            }
            $this->mediaValidator->assertPublishable($owned);
            $media = $ids;
            if (($text === null || $text === '') && $media === []) {
                throw new PostValidationException(['text' => ['Escribe un texto, elige archivos o una plantilla.']]);
            }
        }

        $item = new AutolistItem(['post_template_id' => $templateId, 'text' => $templateId ? null : $text, 'media' => $media ?: null]);
        $item->user_id = $user->id;
        $item->autolist_id = $autolist->id;
        $item->position = $this->lastPosition($autolist) + 1;
        DB::transaction(fn () => $item->save()); // elemento + indice de media en una transaccion

        return $item;
    }

    /**
     * Genera las publicaciones programadas de los proximos `$days` dias. Idempotente.
     *
     * `blocked` = motivo por el que la lista esta parada (una cuenta de destino que ya no sirve): no se gasta ni franja ni contenido.
     * Con feed RSS, antes sondea el feed y anade `rss` = ['added' => entradas nuevas, 'error' => motivo legible o null]; un feed roto no impide generar.
     *
     * @return array{created: int, skipped: int, deferred?: int, blocked?: string, rss?: array{added: int, error: ?string}}
     */
    public function generate(Autolist $autolist, ?int $days = null, ?CarbonImmutable $now = null): array
    {
        $result = ['created' => 0, 'skipped' => 0];
        $days ??= (int) config('social.autolists.horizon_days', 7);
        $now ??= CarbonImmutable::now('UTC');

        $user = User::query()->find($autolist->user_id);
        $brand = Brand::ownedBy($autolist->user_id)->find($autolist->brand_id);
        if (! $autolist->active || ! $user || ! $brand) {
            return $result;
        }

        if ($autolist->rss_url !== null && $autolist->rss_url !== '') {
            $result['rss'] = $this->syncFeed($autolist, $now);
        }

        $blocked = $this->unusableTarget($autolist);
        $lastSlotId = (int) AutolistSlot::withoutUserScope()->where('autolist_id', $autolist->id)->max('id');
        foreach ($this->upcomingSlots($autolist, $brand, $days, $now) as $at) {
            $outcome = $this->fillSlot($autolist->id, $user, $brand, $at, $blocked !== null);
            if ($outcome === null) {
                break; // cola agotada (sin reciclado): no hay mas contenido
            }
            if ($outcome === 'deferred') {
                $result['deferred'] = ($result['deferred'] ?? 0) + 1; // causa temporal: la franja no se registra y se reintenta
            } elseif ($outcome === 'blocked') {
                $result['blocked'] = $blocked;
            } elseif (isset($result[$outcome])) {
                $result[$outcome]++;
            }
        }

        $this->notifyProblems($autolist, $user, $brand, $result, $lastSlotId);
        $autolist->forceFill(['last_generated_at' => $now, 'last_error' => $result['blocked'] ?? null])->save();

        return $result;
    }

    /**
     * Avisa de lo que el usuario tiene que arreglar, solo cuando el motivo es nuevo: la lista parada (como en las series) y las franjas omitidas
     * por su contenido (nuevo = no visto en los ultimos `NOTICE_DAYS`: en una lista con reciclado el mismo elemento vuelve una y otra vez).
     *
     * @param  array{created: int, skipped: int, blocked?: string}  $result
     * @param  int  $lastSlotId  ultima franja registrada antes de esta pasada
     */
    private function notifyProblems(Autolist $autolist, User $user, Brand $brand, array $result, int $lastSlotId): void
    {
        $messages = [];
        if (isset($result['blocked']) && $result['blocked'] !== $autolist->last_error) {
            $messages[] = $result['blocked'];
        }
        if ($result['skipped'] > 0) {
            $skipped = AutolistSlot::withoutUserScope()->where('autolist_id', $autolist->id)->whereNotNull('skipped_reason');
            $known = (clone $skipped)->where('id', '<=', $lastSlotId)->where('created_at', '>=', now()->subDays(self::NOTICE_DAYS))->distinct()->pluck('skipped_reason');
            $new = $skipped->where('id', '>', $lastSlotId)->orderBy('id')->pluck('skipped_reason')->diff($known);
            if ($new->isNotEmpty()) {
                $messages[] = ($new->count() === 1 ? 'Se ha omitido una franja' : "Se han omitido {$new->count()} franjas").' por su contenido: '.$new->unique()->implode(' ');
            }
        }
        foreach ($messages as $message) {
            $user->notify(new AutolistGenerationFailed($brand->uuid, (string) $brand->name, (string) $autolist->name, $message));
        }
    }

    /** Ultima posicion ocupada O ya recorrida: lo que se anade va siempre detras del cursor, aunque los elementos usados se hayan quitado. */
    private function lastPosition(Autolist $autolist): int
    {
        return max((int) AutolistItem::withoutUserScope()->where('autolist_id', $autolist->id)->max('position'), (int) $autolist->last_position);
    }

    /**
     * Sondea el feed de la lista y anade a la cola las entradas nuevas (de la mas antigua a la mas reciente; en la primera lectura solo las
     * `social.rss.initial_entries` mas recientes y el resto de las actuales se dan por vistas). Cada entrada se registra en
     * `autolist_rss_entries` (unica por lista + feed + clave) en la misma transaccion que su elemento, bajo el cerrojo de la lista: dos ejecuciones
     * simultaneas no duplican y una entrada ya vista (aunque se quitara de la cola o se editara en el feed) no vuelve. Con la cola llena las
     * entradas que no caben quedan sin ver y se reintentan. El resultado del sondeo queda en `rss_checked_at` / `rss_error`.
     *
     * @return array{added: int, error: ?string}
     */
    private function syncFeed(Autolist $autolist, CarbonImmutable $now): array
    {
        $added = 0;
        $error = null;

        try {
            $entries = app(RssFetcher::class)->fetch((string) $autolist->rss_url);
            $added = DB::transaction(function () use ($autolist, $entries, &$error) {
                return $this->ingest($autolist->id, (string) $autolist->rss_url, $entries, $error);
            });
        } catch (RssException $e) {
            $error = $e->getMessage();
        } catch (QueryException $e) {
            Log::warning('autolist.rss_failed', ['autolist_id' => $autolist->id, 'exception' => $e::class]);
            $error = 'No se pudieron guardar las entradas del feed.';
        }

        if ($error !== null) {
            Log::notice('autolist.rss_error', ['autolist_id' => $autolist->id, 'error' => $error]);
        }
        $autolist->forceFill(['rss_checked_at' => $now, 'rss_error' => $error])->save();

        return ['added' => $added, 'error' => $error];
    }

    /**
     * @param  list<array{key: string, title: string, link: ?string, summary: string}>  $entries  De la mas reciente a la mas antigua.
     */
    private function ingest(int $autolistId, string $url, array $entries, ?string &$error): int
    {
        $autolist = Autolist::withoutUserScope()->lockForUpdate()->findOrFail($autolistId);
        if ($autolist->rss_url !== $url) {
            return 0; // el feed de la lista cambio mientras se descargaba este: sus entradas ya no son de la lista
        }
        $feed = hash('sha256', $url);
        $room = self::MAX_ITEMS - AutolistItem::withoutUserScope()->where('autolist_id', $autolistId)->count();
        $position = $this->lastPosition($autolist);
        $added = 0;

        $seen = DB::table('autolist_rss_entries')->where('autolist_id', $autolistId)->where('feed_hash', $feed)->whereIn('entry_key', array_column($entries, 'key'))->pluck('entry_key')->flip();
        $fresh = array_values(array_filter($entries, fn (array $e) => ! isset($seen[$e['key']])));

        // Primera lectura del feed (la lista aun no ha visto ninguna entrada): solo las mas recientes entran en la cola; las demas se registran como vistas.
        if ($fresh !== [] && ! DB::table('autolist_rss_entries')->where('autolist_id', $autolistId)->where('feed_hash', $feed)->exists()) {
            foreach (array_slice($fresh, max(0, (int) config('social.rss.initial_entries', 3))) as $old) {
                DB::table('autolist_rss_entries')->insertOrIgnore(['autolist_id' => $autolistId, 'feed_hash' => $feed, 'entry_key' => $old['key'], 'created_at' => now()]);
            }
            $fresh = array_slice($fresh, 0, max(0, (int) config('social.rss.initial_entries', 3)));
        }

        foreach (array_reverse($fresh) as $entry) {
            if ($added >= $room) {
                $error = 'La cola de la autolista está llena: quita contenido para recibir las entradas nuevas del feed.';

                break;
            }
            // La clave unica decide: si otra ejecucion registro esta entrada entre medias, no se inserta nada y no se crea el elemento.
            if (DB::table('autolist_rss_entries')->insertOrIgnore(['autolist_id' => $autolistId, 'feed_hash' => $feed, 'entry_key' => $entry['key'], 'created_at' => now()]) !== 1) {
                continue;
            }

            $item = new AutolistItem(['text' => $entry['title'], 'link' => $entry['link'], 'position' => ++$position]);
            $item->user_id = $autolist->user_id;
            $item->autolist_id = $autolistId;
            $item->save();
            $added++;
        }

        return $added;
    }

    /** URL del feed lista para guardar (null = sin feed): http(s) con IP publica. @throws PostValidationException */
    private function normalizeFeedUrl(?string $url): ?string
    {
        $url = $url !== null ? trim($url) : null;
        if ($url === null || $url === '') {
            return null;
        }
        if (mb_strlen($url) > 2048) {
            throw new PostValidationException(['rss_url' => ['La dirección del feed es demasiado larga.']]);
        }
        try {
            app(UrlGuard::class)->validate($url);
        } catch (UnsafeUrlException $e) {
            throw new PostValidationException(['rss_url' => [$e->getMessage()]]);
        }

        return $url;
    }

    /**
     * Instantes UTC de las franjas de los proximos `$days` dias (hora local de la marca), ordenados.
     *
     * @return list<CarbonImmutable>
     */
    public function upcomingSlots(Autolist $autolist, Brand $brand, int $days, CarbonImmutable $now): array
    {
        $tz = $brand->timezone ?: 'UTC';
        $start = $now->setTimezone($tz)->startOfDay();
        $min = $now->addMinutes(self::LEAD_MINUTES);
        $limit = $now->addDays($days);
        $out = [];

        for ($i = 0; $i <= $days + 1; $i++) {
            $date = $start->addDays($i);
            foreach ((array) $autolist->slots as $slot) {
                if ((int) $slot['day'] !== $date->dayOfWeekIso) {
                    continue;
                }
                [$h, $m] = array_map('intval', explode(':', (string) $slot['time']));
                $at = $date->setTime($h, $m)->utc();
                if ($at->gte($min) && $at->lte($limit)) {
                    $out[$at->getTimestamp()] = $at;
                }
            }
        }
        ksort($out);

        return array_values($out);
    }

    /** @return 'created'|'skipped'|'existing'|'deferred'|'blocked'|null null = cola agotada */
    private function fillSlot(int $autolistId, User $user, Brand $brand, CarbonImmutable $at, bool $blocked): ?string
    {
        $local = $at->setTimezone($brand->timezone ?: 'UTC');
        $localDate = $local->format('Y-m-d');
        $localTime = $local->format('H:i');

        try {
            return DB::transaction(function () use ($autolistId, $user, $brand, $at, $localDate, $localTime, $blocked) {
                // Bloquea la lista: dos ejecuciones simultaneas no se pisan el cursor.
                $autolist = Autolist::withoutUserScope()->lockForUpdate()->findOrFail($autolistId);

                // La franja se reconoce por su fecha/hora LOCAL: si la marca cambio de zona, la franja ya generada no se duplica.
                // Primero por la clave local (una franja concreta); solo si no hay, por el instante (misma hora UTC con otra clave local).
                $bySlot = AutolistSlot::withoutUserScope()->where('autolist_id', $autolistId);
                $existing = (clone $bySlot)->where('local_date', $localDate)->where('local_time', $localTime)->first()
                    ?? (clone $bySlot)->where('slot_at', $at)->first();
                if ($existing) {
                    $this->realign($existing, $user, $at, $localDate, $localTime);

                    return 'existing';
                }

                // Una cuenta pendiente de reconectar es una causa TEMPORAL: no se quema la franja ni se consume el elemento;
                // se reintenta en la siguiente generacion mientras la franja siga siendo futura.
                if ($this->hasTemporarilyUnavailableTarget($autolist)) {
                    return 'deferred';
                }

                $item = $this->nextItem($autolist);
                if ($item === null) {
                    return null;
                }
                if ($blocked) {
                    return 'blocked'; // la causa es de la lista, no del contenido: cambiar de elemento no la arregla
                }

                $slot = new AutolistSlot(['slot_at' => $at, 'local_date' => $localDate, 'local_time' => $localTime]);
                $slot->user_id = $user->id;
                $slot->autolist_id = $autolistId;

                try {
                    $post = $this->posts->create($user, $brand, $this->postData($item, $autolist, $at));
                    $slot->post_id = $post->id;
                    $outcome = 'created';
                } catch (PostValidationException $e) {
                    // Contenido no valido (media borrada, texto largo...): se omite la franja (queda registrada) y la cola avanza.
                    $slot->skipped_reason = mb_substr(collect($e->errors())->flatten()->implode(' '), 0, 255);
                    $outcome = 'skipped';
                }
                $slot->save();

                $item->forceFill(['times_used' => $item->times_used + 1, 'last_used_at' => now()])->save();
                $autolist->forceFill(['cursor' => $autolist->cursor + 1, 'last_position' => $item->position, 'last_item_id' => $item->id])->save();

                return $outcome;
            });
        } catch (UniqueConstraintViolationException) {
            // Carrera con otra ejecucion que reservo la misma franja (unique): idempotente.
            Log::notice('autolist.slot_race', ['autolist_id' => $autolistId]);

            return 'existing';
        }
    }

    /** Franja ya generada con otro instante (cambio de zona de la marca): la publicacion futura sin publicar se mueve al instante correcto. */
    private function realign(AutolistSlot $slot, User $user, CarbonImmutable $at, string $localDate, string $localTime): void
    {
        if ($slot->slot_at?->equalTo($at) && $slot->local_date === $localDate) {
            return;
        }

        if ($slot->post_id) {
            $post = Post::withoutUserScope()->find($slot->post_id);
            if ($post && $post->status === PostStatus::Scheduled && $post->scheduled_at?->gt(now())) {
                try {
                    $this->posts->reschedule($user, $post, $at);
                } catch (PostValidationException) {
                    return; // en vuelo o ya no editable: se deja como esta
                }
            } elseif ($post) {
                return; // publicada o fallida: no se toca
            }
        }

        // Otra franja de la lista ocupa ya ese instante (p. ej. la vecina al cambiar de zona): se aparca en un instante
        // libre lejano para no chocar con unique(autolist_id, slot_at); su propia pasada la realinea despues.
        $occupant = AutolistSlot::withoutUserScope()->where('autolist_id', $slot->autolist_id)->where('slot_at', $at)->whereKeyNot($slot->id)->first();
        if ($occupant) {
            if ($occupant->post_id && Post::withoutUserScope()->whereKey($occupant->post_id)->where('status', '!=', PostStatus::Scheduled->value)->exists()) {
                return; // el ocupante ya publico: ese instante es suyo
            }
            $occupant->forceFill(['slot_at' => $at->addYears(50)->addSeconds($occupant->id)])->save();
        }

        $slot->forceFill(['slot_at' => $at, 'local_date' => $localDate, 'local_time' => $localTime])->save();
    }

    private function hasTemporarilyUnavailableTarget(Autolist $autolist): bool
    {
        $ids = collect((array) $autolist->targets)->pluck('account_id')->map(fn ($id) => (int) $id)->all();

        return $ids !== [] && SocialAccount::withoutUserScope()->whereIn('id', $ids)->where('status', SocialAccount::STATUS_RECONNECT)->exists();
    }

    /** Motivo por el que la lista no puede publicar hasta que el usuario haga algo con sus destinos; null = todos sirven. */
    private function unusableTarget(Autolist $autolist): ?string
    {
        $accounts = SocialAccount::ownedBy($autolist->user_id)->whereIn('id', array_column($autolist->targets, 'account_id'))->get()->keyBy('id');

        foreach ($autolist->targets as $target) {
            $account = $accounts->get($target['account_id']);
            if ($account === null) {
                return 'Una cuenta de destino de la autolista ya no existe: crea otra autolista con una cuenta conectada.';
            }
            if ($account->status === SocialAccount::STATUS_DISCONNECTED) {
                return "La cuenta «{$account->name}» está desconectada: vuelve a conectarla para que la autolista siga generando publicaciones.";
            }
            if (ContentType::tryFrom($target['content_type'])?->isOffered() !== true) {
                return "El tipo de contenido elegido para la cuenta «{$account->name}» ya no está disponible: crea otra autolista con otro tipo.";
            }
        }

        return null;
    }

    /**
     * Siguiente elemento de la cola tras el ultimo usado (por posicion/id, no por indice: borrar elementos no desplaza la cola).
     * Un elemento sin contenido (su plantilla se borro y no tenia texto/media propios) se elimina de la cola.
     */
    private function nextItem(Autolist $autolist): ?AutolistItem
    {
        [$empty, $items] = $autolist->items()->with('template:id')->get()->partition(fn (AutolistItem $i) => $i->isEmpty());
        $empty->each(fn (AutolistItem $i) => $i->delete());

        return $this->following($autolist, $items);
    }

    /**
     * El que sale despues del ultimo usado; con reciclado, o si aun no salio ninguno, se vuelve al principio. Unico criterio de «siguiente»:
     * lo usan la generacion y la pagina.
     *
     * @param  Collection<int, AutolistItem>  $items  En el orden de la cola.
     */
    private function following(Autolist $autolist, Collection $items): ?AutolistItem
    {
        $cursor = [(int) $autolist->last_position, (int) $autolist->last_item_id];

        return $items->first(fn (AutolistItem $i) => $autolist->last_position === null || [$i->position, $i->id] > $cursor)
            ?? ($autolist->recycle ? $items->first() : null);
    }

    /** @return array<string, mixed> */
    private function postData(AutolistItem $item, Autolist $autolist, CarbonImmutable $at): array
    {
        $template = $item->post_template_id
            ? PostTemplate::ownedBy($autolist->user_id)->with('media')->find($item->post_template_id)
            : null;
        $text = $template ? $template->text : $item->text;
        $feedTexts = $template === null && $item->link !== null ? $this->feedTexts($item, $autolist) : null;
        if ($feedTexts !== null) {
            $text = $feedTexts['text'];
        }
        $media = $template ? $template->media->pluck('id')->map(fn ($id) => (int) $id)->all() : array_map('intval', (array) $item->media);

        // Una plantilla de la biblioteca puede traer texto propio por destino (C-03): se conserva en los destinos de la autolista que
        // coinciden (misma cuenta y tipo). Un texto vacio o ausente es vinculado: se publica el texto de la plantilla.
        $own = [];
        foreach ($template ? (array) $template->targets : [] as $tt) {
            if (isset($tt['text']) && trim((string) $tt['text']) !== '') {
                $own[(int) ($tt['account_id'] ?? 0).'|'.($tt['content_type'] ?? '')] = (string) $tt['text'];
            }
        }
        // Elemento de un feed: cada destino con limite mas holgado que el comun conserva su propio texto, mas largo.
        foreach ($feedTexts['targets'] ?? [] as $key => $targetText) {
            if ($targetText !== $text) {
                $own[$key] = $targetText;
            }
        }

        return [
            'text' => $text, 'media' => $media, 'schedule' => true, 'scheduled_at' => $at,
            'targets' => array_map(function ($t) use ($own) {
                $target = ['account_id' => $t['account_id'], 'content_type' => $t['content_type']];
                $key = (int) $t['account_id'].'|'.$t['content_type'];

                return isset($own[$key]) ? $target + ['text' => $own[$key]] : $target;
            }, (array) $autolist->targets),
        ];
    }

    /**
     * Texto de un elemento de feed para cada destino (titulo recortado por palabra + enlace entero, segun el limite y el conteo de su red) y el
     * comun, que es el mas corto (el que cabe en todos).
     *
     * @return array{text: string, targets: array<string, string>}
     */
    private function feedTexts(AutolistItem $item, Autolist $autolist): array
    {
        $accounts = SocialAccount::ownedBy($autolist->user_id)->whereIn('id', collect((array) $autolist->targets)->pluck('account_id')->all())->get()->keyBy('id');
        $texts = [];
        foreach ((array) $autolist->targets as $t) {
            $type = ContentType::tryFrom((string) $t['content_type']);
            $account = $accounts->get((int) $t['account_id']);
            if ($type === null || $account === null) {
                continue;
            }
            $texts[(int) $t['account_id'].'|'.$t['content_type']] = RssText::fit((string) $item->text, $item->link, (array) ($this->mediaValidator->spec($type, null, $account)['text'] ?? []));
        }
        $common = $texts === [] ? trim($item->text."\n".$item->link) : collect($texts)->sortBy(fn (string $s) => mb_strlen($s))->first();

        return ['text' => $common, 'targets' => $texts];
    }

    /**
     * @param  list<array<string, mixed>>  $targets
     * @return list<array{account_id: int, content_type: string}>
     */
    private function normalizeTargets(User $user, Brand $brand, array $targets): array
    {
        $out = [];
        $seen = [];
        foreach (array_values($targets) as $i => $t) {
            $account = SocialAccount::ownedBy($user->id)->where('brand_id', $brand->id)
                ->where('status', '!=', SocialAccount::STATUS_DISCONNECTED)->find((int) ($t['account_id'] ?? 0));
            $type = ContentType::tryFrom((string) ($t['content_type'] ?? ''));
            if (! $account || ! $type || $type->network() !== $account->network || ! $type->isOffered()) {
                throw new PostValidationException(["targets.$i" => ['Destino no válido: elige una cuenta de la marca y un tipo de contenido de su red.']]);
            }
            if (isset($seen[$account->id.'|'.$type->value])) {
                continue;
            }
            $seen[$account->id.'|'.$type->value] = true;
            $out[] = ['account_id' => $account->id, 'content_type' => $type->value];
        }
        if ($out === []) {
            throw new PostValidationException(['targets' => ['Elige al menos una cuenta de destino.']]);
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $slots
     * @return list<array{day: int, time: string}>
     */
    private function normalizeSlots(array $slots): array
    {
        $out = [];
        foreach ($slots as $s) {
            $day = (int) ($s['day'] ?? 0);
            $time = (string) ($s['time'] ?? '');
            if ($day < 1 || $day > 7 || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
                throw new PostValidationException(['slots' => ['Cada franja necesita un día (lunes a domingo) y una hora HH:MM válida.']]);
            }
            $out["$day $time"] = ['day' => $day, 'time' => $time];
        }
        if ($out === []) {
            throw new PostValidationException(['slots' => ['Añade al menos una franja semanal.']]);
        }
        if (count($out) > self::MAX_SLOTS) {
            throw new PostValidationException(['slots' => ['Máximo '.self::MAX_SLOTS.' franjas por autolista.']]);
        }
        ksort($out);

        return array_values($out);
    }
}
