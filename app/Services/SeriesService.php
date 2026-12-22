<?php

namespace App\Services;

use App\Enums\Audience;
use App\Enums\PostStatus;
use App\Exceptions\InvalidPostTransition;
use App\Exceptions\PostStateConflict;
use App\Exceptions\PostValidationException;
use App\Http\Requests\PostRequest;
use App\Mcp\Abilities;
use App\Models\Brand;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\PostSeriesOccurrence;
use App\Models\SocialAccount;
use App\Models\User;
use App\Notifications\PostWorkflowActivity;
use App\Notifications\SeriesGenerationFailed;
use App\Support\Ownership;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Recurrencia (T-19). Una serie (diaria, semanal con dias elegidos o mensual; fin por fecha o por numero de veces) materializa sus
 * ocurrencias como posts reales programados en la zona horaria de la marca. La generacion es idempotente: la clave unica
 * (serie, fecha local) de `post_series_occurrences` se reserva en la MISMA transaccion que crea el post, asi que dos ejecuciones del
 * job (o dos hilos) nunca duplican una ocurrencia. Editar la serie actualiza las ocurrencias futuras pendientes que no se hayan editado a
 * mano; editar una ocurrencia (compositor, API o MCP) la marca como excepcion; cancelar la serie borra las futuras pendientes.
 */
class SeriesService
{
    public const FREQUENCIES = ['diaria', 'semanal', 'mensual'];

    public const HORIZON_DAYS = 45;

    public const MAX_OCCURRENCES = 366;

    public const MAX_ACTIVE_SERIES = 50;

    /** Margen entre pulsar «Recuperar fechas perdidas» y la hora a la que sale la primera ocurrencia recuperada. */
    public const RECOVERY_DELAY_MINUTES = 10;

    public function __construct(
        private readonly PostService $posts,
        private readonly BrandCollaboration $collaboration,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(User $user, Brand $brand, array $data): PostSeries
    {
        Ownership::assert($brand, $user);
        $rule = $this->validatedRule($data, null);
        $payload = $this->validatedPayload($user, $brand, $data, $rule['time_local']);

        if (PostSeries::ownedBy($user->id)->where('status', PostSeries::ACTIVE)->count() >= self::MAX_ACTIVE_SERIES) {
            throw new PostValidationException(['series' => ['Has alcanzado el máximo de series activas.']]);
        }

        $series = new PostSeries($rule + ['payload' => $payload, 'status' => PostSeries::ACTIVE]);
        $series->user_id = $user->id;
        $series->brand_id = $brand->id;
        DB::transaction(fn () => $series->save()); // serie + indice de media en una transaccion

        $this->generate($series);

        return $series->fresh();
    }

    /** @param array<string, mixed> $data */
    public function update(User $user, PostSeries $series, array $data): PostSeries
    {
        $this->assertOwns($user, $series);
        if ($series->status !== PostSeries::ACTIVE) {
            throw new PostValidationException(['series' => ['La serie esta cancelada.']]);
        }
        $brand = Brand::withoutUserScope()->findOrFail($series->brand_id);

        $merged = array_replace($this->ruleInput($series), Arr::only($data, ['frequency', 'weekdays', 'time_local', 'starts_on', 'ends_on', 'max_occurrences']));
        if (array_key_exists('weekdays', $data) === false && array_key_exists('frequency', $data) && $data['frequency'] !== 'semanal') {
            $merged['weekdays'] = null;
        }
        $rule = $this->validatedRule($merged, $series);
        $payloadIn = array_replace($series->payload, Arr::only($data, ['text', 'media', 'targets', 'requires_approval']));
        $payload = $this->validatedPayload($user, $brand, $payloadIn, $rule['time_local']);

        $wasApproval = (bool) ($series->payload['requires_approval'] ?? false);
        // Quitar la aprobación programa las pendientes: con una clave exige el mismo permiso que aprobarlas (API y MCP). La web no usa token.
        if ($wasApproval && ! ($payload['requires_approval'] ?? false) && $user->currentAccessToken() !== null) {
            abort_unless($user->tokenCan(Abilities::POSTS_APPROVE), 403, 'Falta el permiso '.Abilities::POSTS_APPROVE.'.');
        }
        $ruleChanged = ! $this->sameRule($rule, $this->ruleInput($series));
        DB::transaction(fn () => $series->forceFill($rule + ['payload' => $payload] + ($ruleChanged ? ['rule_changed_at' => now()] : []))->save());

        // Retener/liberar, reconciliar y generar en UNA tanda: los aprobadores reciben un solo aviso agrupado, no uno por ocurrencia.
        $failed = 0;
        $ids = $this->posts->collectApprovalRequests(function () use ($user, $series, $wasApproval, &$failed): void {
            $this->syncApproval($series->fresh(), $wasApproval);
            $failed = $this->reconcile($user, $series->fresh());
            $this->generate($series->fresh());
        });
        $this->notifyApprovers($series->fresh(), $ids);

        if ($failed > 0) {
            throw new PostValidationException(['series' => ['La serie se ha guardado, pero '.self::futurePosts($failed).' no se '.($failed === 1 ? 'ha' : 'han').' podido actualizar y '.($failed === 1 ? 'conserva' : 'conservan').' lo anterior. Vuelve a guardarla o edítalas desde el calendario.']]);
        }

        return $series->fresh();
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $b */
    private function sameRule(array $a, array $b): bool
    {
        ksort($a);
        ksort($b);

        return json_encode($a) === json_encode($b);
    }

    /**
     * Cambiar `requires_approval` alcanza tambien a las ocurrencias YA generadas (CWE-863): al activarla, las futuras aun no publicadas pasan a
     * pendientes y dejan de programarse; al desactivarla, las pendientes se programan. Las ya aprobadas, rechazadas o publicadas no se tocan.
     */
    private function syncApproval(PostSeries $series, bool $was): void
    {
        $now = (bool) ($series->payload['requires_approval'] ?? false);
        if ($now === $was) {
            return;
        }
        foreach ($this->pendingPosts($series) as $post) {
            $now ? $this->posts->holdForApproval($post) : $this->posts->releaseApproval($post);
        }
    }

    /** Un unico aviso por serie y tanda a los aprobadores de la marca: «N publicaciones de la serie … pendientes de aprobacion». @param list<int> $postIds */
    private function notifyApprovers(PostSeries $series, array $postIds): void
    {
        if ($postIds === []) {
            return;
        }
        $brand = Brand::withoutUserScope()->find($series->brand_id);
        $count = count($postIds);
        $message = $count.($count === 1 ? ' publicación' : ' publicaciones').' de la serie de «'.$brand?->name.'» pendientes de aprobación.';
        foreach ($this->collaboration->approvers((int) $series->brand_id) as $approver) {
            $approver->notify(new PostWorkflowActivity('approval_requested', null, $brand?->uuid, (string) $brand?->name, $message, (string) ($series->payload['text'] ?? '')));
        }
    }

    /**
     * Cancela la serie y borra sus ocurrencias futuras pendientes. Idempotente: repetirla reintenta las que no se pudieron borrar.
     *
     * @throws PostValidationException La serie queda cancelada, pero alguna ocurrencia sigue programada.
     */
    public function cancel(User $user, PostSeries $series): PostSeries
    {
        $this->assertOwns($user, $series);
        if ($series->status !== PostSeries::CANCELLED) {
            $series->forceFill(['status' => PostSeries::CANCELLED, 'cancelled_at' => now()])->save();
        }

        $failed = 0;
        foreach ($this->pendingPosts($series) as $post) {
            $failed += $this->attempt(fn () => $this->posts->delete($user, $post)) ? 0 : 1;
        }
        if ($failed > 0) {
            throw new PostValidationException(['series' => ['La serie está cancelada, pero '.self::futurePosts($failed).' no se '.($failed === 1 ? 'ha podido borrar y sigue programada. Bórrala' : 'han podido borrar y siguen programadas. Bórralas').' desde el calendario o vuelve a cancelar la serie.']]);
        }

        return $series->fresh();
    }

    private static function futurePosts(int $n): string
    {
        return $n.($n === 1 ? ' publicación futura' : ' publicaciones futuras');
    }

    /**
     * Cambia una ocurrencia sin cortar las demas. Que ya no se pueda tocar (en vuelo o publicada) es lo esperado y se deja como esta;
     * cualquier otro error se registra y devuelve `false` para que quien llama lo diga.
     */
    private function attempt(\Closure $change): bool
    {
        try {
            $change();
        } catch (InvalidPostTransition|PostStateConflict) {
            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }

    /**
     * Genera las ocurrencias de los proximos dias de UNA serie. Idempotente. Devuelve cuantas ha creado esta pasada.
     */
    public function generate(PostSeries $series, ?CarbonImmutable $now = null): int
    {
        if ($series->status !== PostSeries::ACTIVE) {
            return 0;
        }
        $brand = Brand::withoutUserScope()->find($series->brand_id);
        $user = User::query()->find($series->user_id);
        if ($brand === null || $user === null) {
            return 0;
        }
        $tz = $brand->timezone ?: 'UTC';
        $now ??= CarbonImmutable::now('UTC');
        $horizon = $now->setTimezone($tz)->startOfDay()->addDays(self::HORIZON_DAYS);

        $created = 0;
        $failure = null;
        $ids = $this->posts->collectApprovalRequests(function () use ($series, $brand, $user, $tz, $now, $horizon, &$created, &$failure): void {
            foreach ($this->dates($series, $horizon) as $date) {
                $at = CarbonImmutable::parse($date.' '.$series->time_local, $tz);
                if ($at->utc()->lte($now)) {
                    continue; // pasada: no se crea (cuenta para el numero de veces, pero no se publica con retraso)
                }
                if (PostSeriesOccurrence::query()->where('series_id', $series->id)->whereDate('occurrence_date', $date)->exists()) {
                    continue;
                }

                try {
                    $this->materialize($series, $brand, $user, $date, $at);
                    $created++;
                } catch (UniqueConstraintViolationException) {
                    continue; // otra ejecucion la creo entre medias
                } catch (PostValidationException $e) {
                    // p. ej. cuenta desconectada: se reintenta en la siguiente pasada, sin duplicar. El fallo NO se traga: queda en la serie y se avisa.
                    $failure ??= $e->getMessage();
                }
            }
        });
        $this->notifyApprovers($series, $ids);

        $this->recordOutcome($series, $brand, $user, $failure);

        return $created;
    }

    /**
     * Fechas perdidas que se pueden recuperar (T-32): las que ya pasaron SIN ocurrencia, desde que existe la serie y dentro de
     * `social.series.recovery_days`. Las mas antiguas no se reconstruyen: publicar con semanas de retraso no tiene sentido.
     *
     * @return list<string> fechas locales Y-m-d
     */
    public function recoverableDates(PostSeries $series, ?CarbonImmutable $now = null, ?string $timezone = null, ?array $existing = null): array
    {
        if ($series->status !== PostSeries::ACTIVE) {
            return [];
        }
        $tz = $timezone ?? (Brand::withoutUserScope()->whereKey($series->brand_id)->value('timezone') ?: 'UTC');
        $now ??= CarbonImmutable::now('UTC');
        $floor = $now->subDays((int) config('social.series.recovery_days', 2));
        // Desde que existe la serie Y desde el ultimo cambio de su regla: una fecha que la regla vigente no tenia cuando debio generarse no se perdio.
        $since = CarbonImmutable::instance($series->created_at ?? $now);
        if ($series->rule_changed_at !== null && $series->rule_changed_at->gt($since)) {
            $since = CarbonImmutable::instance($series->rule_changed_at);
        }
        $existing ??= PostSeriesOccurrence::query()->where('series_id', $series->id)->get()->map(fn ($o) => $o->occurrence_date->format('Y-m-d'))->all();
        $existing = array_flip($existing);

        $out = [];
        foreach ($this->dates($series, $now->setTimezone($tz)->startOfDay()) as $date) {
            $at = CarbonImmutable::parse($date.' '.$series->time_local, $tz);
            if ($at->utc()->gt($now) || $at->utc()->lt($floor) || $at->utc()->lt($since) || isset($existing[$date])) {
                continue;
            }
            $out[] = $date;
        }

        return $out;
    }

    /**
     * «Recuperar fechas perdidas» (T-32), accion explicita del usuario: crea una ocurrencia por cada fecha recuperable, programada
     * unos minutos despues (no se puede programar en el pasado) y escalonada. Respeta la aprobacion de la serie. Devuelve cuantas creo.
     */
    public function recover(User $user, PostSeries $series, ?CarbonImmutable $now = null): int
    {
        $this->assertOwns($user, $series);
        if ($series->status !== PostSeries::ACTIVE) {
            throw new PostValidationException(['series' => ['La serie esta cancelada.']]);
        }
        $brand = Brand::withoutUserScope()->findOrFail($series->brand_id);
        $now ??= CarbonImmutable::now('UTC');

        // Un lock por serie: dos recuperaciones a la vez (doble clic, web + API) no escalonan sobre las mismas horas ni se pisan.
        $lock = Cache::lock('series-recover:'.$series->id, 30);
        if (! $lock->get()) {
            throw new PostValidationException(['series' => ['Ya hay una recuperación en curso para esta serie.']]);
        }

        try {
            $created = 0;
            $failure = null;
            $ids = $this->posts->collectApprovalRequests(function () use ($series, $brand, $user, $now, &$created, &$failure): void {
                foreach ($this->recoverableDates($series->fresh(), $now) as $date) {
                    try {
                        $this->materialize($series, $brand, $user, $date, $now->addMinutes(self::RECOVERY_DELAY_MINUTES * ($created + 1)));
                        $created++;
                    } catch (UniqueConstraintViolationException) {
                        continue; // otra ejecucion la creo entre medias
                    } catch (PostValidationException $e) {
                        $failure ??= $e;
                    }
                }
            });
            $this->notifyApprovers($series, $ids);
            if ($created === 0 && $failure !== null) {
                throw $failure; // la causa sigue sin resolverse: se dice al usuario en vez de callar
            }

            return $created;
        } finally {
            $lock->release();
        }
    }

    /** Reserva la fecha y crea su post en UNA transaccion: si otra pasada ya tiene la fecha, el unique aborta y no queda ningun post. */
    private function materialize(PostSeries $series, Brand $brand, User $user, string $date, CarbonImmutable $at): void
    {
        DB::transaction(function () use ($series, $brand, $user, $date, $at): void {
            $slot = PostSeriesOccurrence::query()->create(['series_id' => $series->id, 'occurrence_date' => $date]);
            $post = $this->posts->create($user, $brand, $this->occurrenceData($series, $at->setTimezone($brand->timezone ?: 'UTC')));
            Post::withoutUserScope()->whereKey($post->id)->update(['series_id' => $series->id]);
            $slot->forceFill(['post_id' => $post->id])->save();
        });
    }

    /**
     * Deja el resultado de la pasada en la serie: el motivo del fallo (visible en la UI, la API y el MCP) o lo limpia si esta vez no hubo
     * ninguno. Se avisa al usuario solo si el motivo es nuevo, para no repetir el aviso cada hora. Las fechas que pasan mientras la serie
     * falla NO se recuperan solas: `generate()` salta las pasadas y la serie sigue desde la proxima fecha futura. Recuperarlas es opcional y explicito (`recover()`).
     */
    private function recordOutcome(PostSeries $series, Brand $brand, User $user, ?string $failure): void
    {
        if ($failure === null) {
            if ($series->last_error !== null) {
                $series->forceFill(['last_error' => null, 'last_error_at' => null])->save();
            }

            return;
        }

        $changed = $series->last_error !== $failure;
        $series->forceFill(['last_error' => mb_substr($failure, 0, 1000), 'last_error_at' => now()])->save();

        if ($changed) {
            $user->notify(new SeriesGenerationFailed($series->uuid, $brand->uuid, (string) $brand->name, mb_substr($failure, 0, 300), (string) ($series->payload['text'] ?? '')));
        }
    }

    /** Fechas locales (Y-m-d) de la serie hasta `$until`, respetando fin por fecha y por numero de veces. @return list<string> */
    public function dates(PostSeries $series, CarbonImmutable $until): array
    {
        $start = CarbonImmutable::parse($series->starts_on->format('Y-m-d'), 'UTC')->startOfDay();
        $end = $series->ends_on ? CarbonImmutable::parse($series->ends_on->format('Y-m-d'), 'UTC')->startOfDay() : null;
        $limitDate = CarbonImmutable::parse($until->format('Y-m-d'), 'UTC')->startOfDay();
        $max = $series->max_occurrences;
        $weekdays = array_map('intval', (array) ($series->weekdays ?: [$start->isoWeekday()]));

        // Sin tope de numero de veces no hace falta recorrer desde el origen: se salta hasta una semana antes de hoy.
        $floor = CarbonImmutable::now('UTC')->subDays(7)->startOfDay();
        $skip = 0;
        if ($max === null && $start->lt($floor)) {
            $skip = $series->frequency === 'mensual' ? (int) $start->diffInMonths($floor) : (int) $start->diffInDays($floor);
        }

        $out = [];
        $n = 0;
        for ($i = $skip; $i < $skip + 4000; $i++) {
            $day = match ($series->frequency) {
                'diaria' => $start->addDays($i),
                'semanal' => $start->addDays($i),
                default => $start->addMonthsNoOverflow($i),
            };
            if ($day->gt($limitDate) || ($end !== null && $day->gt($end))) {
                break;
            }
            if ($series->frequency === 'semanal' && ! in_array($day->isoWeekday(), $weekdays, true)) {
                continue;
            }
            $n++;
            if ($max !== null && $n > $max) {
                break;
            }
            $out[] = $day->format('Y-m-d');
        }

        return $out;
    }

    /** Genera las ocurrencias de todas las series activas (job programado). Un error en una serie se registra y no impide las demas. */
    public function generateAll(): int
    {
        $total = 0;
        PostSeries::withoutUserScope()->where('status', PostSeries::ACTIVE)->orderBy('id')->each(function (PostSeries $s) use (&$total) {
            try {
                $total += $this->generate($s);
            } catch (Throwable $e) {
                report($e);
            }
        });

        return $total;
    }

    /**
     * Las cien series mas recientes del usuario que ve esa audiencia. Los destinos estan en el JSON de la serie: las que no tienen ninguno
     * visible se descartan al leer, por tandas, para que no ocupen sitio entre las cien.
     *
     * @return Collection<int, PostSeries>
     */
    public function latest(User $user, Audience $audience): Collection
    {
        return PostSeries::ownedBy($user->id)->lazyByIdDesc(100)
            ->filter(fn (PostSeries $s) => $audience->seesAny(ExternalAccess::networksOf($s->payload['targets'] ?? [])))
            ->take(100)->values()->collect();
    }

    /** @return array<string, mixed> */
    public function present(PostSeries $series, Audience $audience = Audience::Web): array
    {
        return $this->presentMany([$series], $audience)[0];
    }

    /**
     * Presenta varias series con consultas en bloque (marcas, ocurrencias y posts de TODAS a la vez): el listado no hace una consulta por serie
     * ni por fecha recuperable.
     *
     * @param  iterable<PostSeries>  $seriesList
     * @return list<array<string, mixed>>
     */
    public function presentMany(iterable $seriesList, Audience $audience = Audience::Web): array
    {
        $seriesList = collect($seriesList)->values();
        $ids = $seriesList->pluck('id')->all();
        $allRows = PostSeriesOccurrence::query()->whereIn('series_id', $ids)->orderBy('occurrence_date')->get()->groupBy('series_id');
        $posts = Post::withoutUserScope()->withTrashed()->visibleTo($audience)->when($audience === Audience::External, fn ($q) => $q->with('targets'))->whereIn('id', $allRows->flatten(1)->pluck('post_id')->filter()->unique())->get()->keyBy('id');
        $brands = Brand::withoutUserScope()->whereIn('id', $seriesList->pluck('brand_id')->unique())->get(['id', 'uuid', 'timezone'])->keyBy('id');
        $accountIds = $seriesList->flatMap(fn (PostSeries $series) => array_column($series->payload['targets'] ?? [], 'account_id'))->unique();
        $accounts = SocialAccount::withoutUserScope()->whereIn('id', $accountIds)->get(['id', 'uuid', 'user_id'])->keyBy('id');

        return $seriesList->map(fn (PostSeries $series) => $this->presentOne($series, $allRows->get($series->id, collect()), $posts, $brands->get($series->brand_id), $accounts, $audience))->all();
    }

    /**
     * @param  Collection<int, PostSeriesOccurrence>  $rows
     * @param  Collection<int, Post>  $posts
     * @return array<string, mixed>
     */
    private function presentOne(PostSeries $series, Collection $rows, Collection $posts, ?Brand $brand, Collection $accounts, Audience $audience): array
    {
        $targets = collect($series->payload['targets'] ?? []);
        $webOnly = $audience->hiddenAmong(ExternalAccess::networksOf($targets));
        $visible = $rows->filter(fn ($r) => $audience === Audience::Web || $r->post_id === null || $posts->has($r->post_id));

        return [
            'id' => $series->uuid,
            'brand_id' => $brand?->uuid,
            'frequency' => $series->frequency,
            'weekdays' => $series->weekdays,
            'time_local' => $series->time_local,
            'starts_on' => $series->starts_on->format('Y-m-d'),
            'ends_on' => $series->ends_on?->format('Y-m-d'),
            'max_occurrences' => $series->max_occurrences,
            'status' => $series->status,
            // El motivo puede ser de una red que esa audiencia no ve.
            'last_error' => $webOnly === [] ? $series->last_error : null,
            'last_error_at' => $webOnly === [] ? $series->last_error_at?->toIso8601String() : null,
            'text' => $series->payload['text'] ?? null,
            'requires_approval' => (bool) ($series->payload['requires_approval'] ?? false),
            'recoverable' => count($this->recoverableDates($series, null, $brand?->timezone ?: 'UTC', $rows->map(fn ($r) => $r->occurrence_date->format('Y-m-d'))->all())),
            'targets' => $targets->filter(fn ($t) => $audience->hiddenAmong(ExternalAccess::networksOf([$t])) === [])->values()->map(function ($t) use ($accounts, $series) {
                $account = $accounts->get($t['account_id'] ?? null);

                return ['account_id' => $account?->user_id === $series->user_id ? $account->uuid : null] + Arr::only($t, ['content_type', 'manual']);
            })->all(),
            'generated' => $visible->count(),
            'occurrences' => $visible->take(60)->map(fn ($r) => [
                'date' => $r->occurrence_date->format('Y-m-d'),
                'post_id' => $posts->get($r->post_id)?->uuid,
                'status' => $posts->get($r->post_id)?->trashed() ? 'eliminada' : $posts->get($r->post_id)?->statusFor($audience)->value,
                'edited' => (bool) $posts->get($r->post_id)?->series_exception,
            ])->values()->all(),
        ] + ($webOnly === [] ? [] : ['web_only_networks' => $webOnly]);
    }

    // ------------------------------------------------------------------ internals

    private function assertOwns(User $user, PostSeries $series): void
    {
        Ownership::assert($series, $user);
    }

    /** @return array<string, mixed> */
    private function ruleInput(PostSeries $series): array
    {
        return [
            'frequency' => $series->frequency, 'weekdays' => $series->weekdays, 'time_local' => $series->time_local,
            'starts_on' => $series->starts_on->format('Y-m-d'), 'ends_on' => $series->ends_on?->format('Y-m-d'), 'max_occurrences' => $series->max_occurrences,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{frequency: string, weekdays: ?list<int>, time_local: string, starts_on: string, ends_on: ?string, max_occurrences: ?int}
     */
    private function validatedRule(array $data, ?PostSeries $current): array
    {
        $v = Validator::make($data, [
            'frequency' => ['required', 'in:'.implode(',', self::FREQUENCIES)],
            'weekdays' => ['nullable', 'array', 'max:7'],
            'weekdays.*' => ['integer', 'between:1,7'],
            'time_local' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'starts_on' => ['required', 'date_format:Y-m-d', ...($current === null || ($data['starts_on'] ?? null) !== $current->starts_on->format('Y-m-d') ? ['after_or_equal:'.now()->subYear()->format('Y-m-d')] : [])],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'max_occurrences' => ['nullable', 'integer', 'between:1,'.self::MAX_OCCURRENCES],
        ], [
            'frequency.in' => 'La frecuencia debe ser diaria, semanal o mensual.',
            'time_local.regex' => 'La hora debe tener el formato HH:MM.',
            'ends_on.after_or_equal' => 'El fin no puede ser anterior al inicio.',
            'starts_on.after_or_equal' => 'El inicio no puede ser de hace más de un año.',
        ]);
        $clean = $v->validate();

        $weekdays = null;
        if ($clean['frequency'] === 'semanal') {
            $weekdays = collect($clean['weekdays'] ?? [])->map(fn ($d) => (int) $d)->unique()->sort()->values()->all();
            if ($weekdays === []) {
                $weekdays = [CarbonImmutable::parse($clean['starts_on'])->isoWeekday()];
            }
        }

        // Una serie sin fin ni numero de veces es valida (abierta); el horizonte limita lo que se materializa.
        return [
            'frequency' => $clean['frequency'], 'weekdays' => $weekdays, 'time_local' => $clean['time_local'], 'starts_on' => $clean['starts_on'],
            'ends_on' => ($clean['ends_on'] ?? null) ?: null, 'max_occurrences' => isset($clean['max_occurrences']) ? (int) $clean['max_occurrences'] : null,
        ];
    }

    /**
     * Valida el contenido con las mismas reglas de formato y el mismo planificador que un post normal.
     *
     * @param  array<string, mixed>  $data
     * @return array{text: ?string, media: list<int>, targets: list<array<string, mixed>>, requires_approval: bool}
     */
    private function validatedPayload(User $user, Brand $brand, array $data, string $time): array
    {
        $rules = Arr::only(PostRequest::internalRules(), ['text', 'media', 'media.*', 'targets', 'targets.*.account_id', 'targets.*.content_type', 'targets.*.text', 'targets.*.first_comment', 'targets.*.media', 'targets.*.media.*', 'targets.*.media.*.id', 'targets.*.media.*.alt', 'targets.*.media.*.cover_id', 'targets.*.options']);
        $rules['targets.*.manual'] = ['nullable', 'boolean'];
        $rules['requires_approval'] = ['nullable', 'boolean'];
        $rules['targets'] = ['required', 'array', 'min:1', 'max:40'];
        $clean = Validator::make($data, $rules)->validate();

        $payload = [
            'text' => $clean['text'] ?? null,
            'media' => array_values(array_map('intval', $clean['media'] ?? [])),
            'targets' => array_values(array_map(fn ($t) => Arr::only($t, ['account_id', 'content_type', 'text', 'first_comment', 'media', 'options', 'manual']), $clean['targets'])),
            'requires_approval' => (bool) ($clean['requires_approval'] ?? false),
        ];

        $probe = CarbonImmutable::now($brand->timezone ?: 'UTC')->addDay()->format('Y-m-d').'T'.$time;
        $errors = $this->posts->validate($user, $brand, $payload + ['schedule' => true, 'scheduled_at' => $probe]);
        if ($errors !== []) {
            throw new PostValidationException($errors);
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    private function occurrenceData(PostSeries $series, CarbonImmutable $localAt): array
    {
        return $series->payload + ['schedule' => true, 'scheduled_at' => $localAt->format('Y-m-d\TH:i')];
    }

    /** @return list<Post> ocurrencias futuras pendientes (borrador/programada) de la serie */
    private function pendingPosts(PostSeries $series, bool $onlyUnedited = false): array
    {
        return Post::withoutUserScope()->where('series_id', $series->id)
            ->when($onlyUnedited, fn ($q) => $q->where('series_exception', false))
            ->whereIn('status', [PostStatus::Draft->value, PostStatus::Scheduled->value])
            ->where('scheduled_at', '>', now())
            ->orderBy('scheduled_at')->get()->all();
    }

    /** Aplica el cambio de la serie a las ocurrencias futuras pendientes que no se editaron a mano. Devuelve cuantas han fallado. */
    private function reconcile(User $user, PostSeries $series): int
    {
        $brand = Brand::withoutUserScope()->findOrFail($series->brand_id);
        $tz = $brand->timezone ?: 'UTC';
        $valid = array_flip($this->dates($series, CarbonImmutable::now($tz)->startOfDay()->addDays(self::HORIZON_DAYS)));

        $failed = 0;
        foreach ($this->pendingPosts($series, true) as $post) {
            $row = PostSeriesOccurrence::query()->where('series_id', $series->id)->where('post_id', $post->id)->first();
            $date = $row?->occurrence_date->format('Y-m-d');
            $failed += $this->attempt(function () use ($user, $post, $series, $row, $date, $valid, $tz): void {
                if ($date === null || ! isset($valid[$date])) {
                    $this->posts->delete($user, $post);
                    $row?->delete(); // la fecha deja de ser de la serie: si vuelve a serlo, se podra regenerar
                } else {
                    $at = CarbonImmutable::parse($date.' '.$series->time_local, $tz);
                    if ($at->lte(now())) {
                        $at = $post->scheduled_at->copy()->setTimezone($tz); // la hora nueva de hoy ya paso: sale a la suya, con el contenido nuevo
                    }
                    // Una ocurrencia que espera aprobacion se queda como borrador: solo se programa la que ya es publicable.
                    $this->posts->update($user, $post, $series->payload + ['schedule' => $post->isPublishable(), 'scheduled_at' => $at->format('Y-m-d\TH:i')]);
                    Post::withoutUserScope()->whereKey($post->id)->update(['series_exception' => false]);
                }
            }) ? 0 : 1;
        }

        return $failed;
    }
}
