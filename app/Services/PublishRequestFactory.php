<?php

namespace App\Services;

use App\Connectors\Data\PublishMedia;
use App\Connectors\Data\PublishRequest;
use App\Connectors\Exceptions\PermanentPublishException;
use App\Connectors\Network;
use App\Connectors\Support\StepBudget;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\PublishAttempt;
use App\Models\SocialAccount;
use App\Support\TargetMedia;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/** Construye la peticion normalizada de un destino (texto, media con URL firmada, opciones). */
class PublishRequestFactory
{
    public function make(PostTarget $target, ?SocialAccount $account = null, ?StepBudget $budget = null): PublishRequest
    {
        $post = Post::withoutUserScope()->withTrashed()->findOrFail($target->post_id);
        $ttl = (int) config('publishing.media_url_ttl_minutes', 720);
        $target->setRelation('post', $post); // el texto efectivo usa este post (tambien si esta en la papelera)

        $media = $this->effectiveMedia($target, $post, $ttl);
        $status = $target->status;
        // Escritura directa y minima: sin cambio de estado, para sobrevivir a un fallo del paso siguiente.
        $save = function (?string $reference, ?array $progress, ?Closure $only = null) use ($target, $account): bool {
            $changes = $reference !== null ? ['external_reference' => $reference] : [];
            if ($progress !== null) {
                $changes['progress'] = $progress === [] ? null : json_encode($progress);
            }
            if ($changes === []) {
                return true;
            }
            if ($target->network === Network::YouTube) {
                $changes['youtube_verified_at'] = now();
            }
            $row = PostTarget::withoutUserScope()->whereKey($target->id);
            if ($only !== null) {
                $only($row);
            }
            $saved = YouTubeDataService::whileAuthorized($account, fn () => $row->update($changes + ['updated_at' => now()]));

            return $saved !== null && ($only === null || $saved === 1);
        };

        return new PublishRequest(
            targetId: $target->id,
            type: $target->content_type,
            // Texto EFECTIVO del destino (ADR-005): el propio si lo tiene y, si no, el de la plantilla. Es lo que se publica Y lo que
            // `findPublished` compara al reintentar.
            text: $target->effectiveText(),
            media: $media,
            options: $target->options ?? [],
            reference: $target->external_reference,
            // Margen de 5 min antes de la hora programada Y del primer intento de este destino: desde ahi se busca lo ya publicado
            // al reintentar. Si la fecha se movio despues (p. ej. «Publicar ahora»), lo publicado en un intento ambiguo anterior
            // sigue dentro de la ventana y no se duplica.
            since: $this->searchWindowStart($target, $post->scheduled_at),
            progress: array_diff_key((array) ($target->progress ?? []), ['reconcile' => 1]),
            checkpoint: fn (?string $reference, ?array $progress): bool => $save($reference, $progress),
            budget: $budget,
            // Un solo UPDATE con la condicion dentro: de varias pasadas a la vez solo una cambia la fila.
            claim: fn (string $key, mixed $expected, array $progress, ?string $reference): bool => $save($reference, $progress, fn (Builder $row) => $row
                ->where('status', $status)
                ->when($expected === null, fn (Builder $q) => $q->whereNull("progress->$key"), fn (Builder $q) => $q->where("progress->$key", $expected))),
            // Tambien la referencia: LinkedIn guarda ahi el id en cuanto lo recibe, antes de cerrar el destino.
            taken: fn (string $externalId): bool => PostTarget::withoutUserScope()->where('network', $target->network)->whereKeyNot($target->id)
                ->where(fn (Builder $q) => $q->where('external_id', $externalId)->orWhere('external_reference', $externalId))->exists(),
        );
    }

    /**
     * Media EFECTIVA del destino (T-17): la propia (mismos ids, orden, alt y portada guardados) o la comun del post. Es la unica
     * forma de resolver la media que se publica; la validacion usa la misma fuente (`TargetMedia::effective`).
     *
     * @return list<PublishMedia>
     */
    private function effectiveMedia(PostTarget $target, Post $post, int $ttl): array
    {
        $commonIds = $target->media === null ? $post->media()->pluck('media_assets.id')->map(fn ($id) => (int) $id)->all() : [];
        $items = TargetMedia::effective($target, $commonIds);
        $ids = array_values(array_unique(array_filter(array_merge(array_column($items, 'id'), array_column($items, 'cover_id')))));
        $assets = MediaAsset::withoutUserScope()->whereIn('id', $ids)->get()->keyBy('id');

        $out = [];
        foreach ($items as $item) {
            $asset = $assets->get($item['id']);
            // Una media efectiva que falta (borrada tras guardar) no se omite en silencio: se publicaria otra cosa.
            if ($asset === null) {
                throw new PermanentPublishException("El archivo {$item['id']} de la media de este destino ya no existe: edítalo y vuelve a elegir la media.", 'media_inexistente');
            }
            $cover = $item['cover_id'] !== null ? $assets->get($item['cover_id']) : null;
            if ($item['cover_id'] !== null && $cover === null) {
                throw new PermanentPublishException("La portada {$item['cover_id']} de este destino ya no existe: edítalo y vuelve a elegir la portada.", 'media_inexistente');
            }
            $out[] = $this->publishMedia($asset, $ttl, $item['alt'], $cover !== null ? $this->publishMedia($cover, $ttl) : null);
        }

        return $out;
    }

    private function publishMedia(MediaAsset $m, int $ttl, ?string $alt = null, ?PublishMedia $cover = null): PublishMedia
    {
        return new PublishMedia(
            id: $m->id,
            kind: $m->kind,
            mime: $m->mime,
            url: $m->publicUrl($ttl),
            width: $m->width,
            height: $m->height,
            duration: $m->duration,
            fps: $m->fps,
            size: $m->size,
            disk: $m->disk,
            path: $m->path,
            source: $m->source,
            alt: $alt,
            cover: $cover,
        );
    }

    /** Inicio de la ventana donde se busca lo ya publicado: 5 min antes de la hora programada o del primer intento, el que sea anterior. */
    public function searchWindowStart(PostTarget $target, ?CarbonInterface $scheduledAt): ?CarbonInterface
    {
        $first = PublishAttempt::withoutUserScope()->where('post_target_id', $target->id)->where('attempt_no', 1)->latest('id')->value('started_at');
        $first = $first !== null ? CarbonImmutable::parse($first) : null;
        $start = $scheduledAt !== null && $first !== null ? ($first->lt($scheduledAt) ? $first : $scheduledAt) : ($scheduledAt ?? $first);

        return $start?->copy()->subMinutes(5);
    }

    private function earliest(?CarbonInterface $a, ?CarbonInterface $b): ?CarbonInterface
    {
        return $a !== null && $b !== null ? ($a->lt($b) ? $a : $b) : ($a ?? $b);
    }

    /**
     * Peticion para reconciliar un intento anterior a una edicion: lleva la referencia, el progreso, el texto, las opciones, la
     * duracion y la ventana del contenido VIEJO (guardados en `progress.reconcile`), y comparte el presupuesto de tiempo de `$base`.
     *
     * @param  array<string, mixed>  $reconcile
     */
    public function makeReconcile(PublishRequest $base, array $reconcile): PublishRequest
    {
        $media = $base->media;
        if ($media !== [] && array_key_exists('duration', $reconcile)) {
            $media[0] = $media[0]->withDuration($reconcile['duration']);
        }

        return new PublishRequest(
            targetId: $base->targetId,
            type: $base->type,
            text: array_key_exists('text', $reconcile) ? $reconcile['text'] : $base->text,
            media: $media,
            options: $reconcile['options'] ?? $base->options,
            reference: $reconcile['reference'] ?? null,
            // La ventana del contenido viejo nunca empieza DESPUES del primer intento del destino (`$base->since` ya lo incluye): un `since`
            // guardado con una fecha reprogramada despues de un intento ambiguo perderia lo publicado entonces (revision F2 i2, N1).
            since: $this->earliest(isset($reconcile['since']) ? CarbonImmutable::parse($reconcile['since']) : null, $base->since),
            progress: (array) ($reconcile['progress'] ?? []),
            budget: $base->budget(),
            taken: $base->isTaken(...),
        );
    }
}
