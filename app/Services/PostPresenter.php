<?php

namespace App\Services;

use App\Enums\Audience;
use App\Models\Post;
use App\Models\PostTarget;
use App\Support\TargetMedia;

/**
 * Representacion unica de un post para la API REST y el MCP (misma forma en ambos canales, T-17); tambien la devuelven las acciones del flujo en la web.
 * Fuera de la web no salen los destinos de las redes que solo se gestionan alli: el estado es el de los demas y `web_only_networks` dice cuales faltan.
 */
class PostPresenter
{
    /** @return array<string, mixed> */
    public function present(Post $post, Audience $audience, ?array $mediaUuids = null): array
    {
        $post->loadMissing(['brand', 'campaign', 'series', 'targets.account', 'targets.mediaItems', 'media']);
        $tz = $post->brand?->timezone ?: 'UTC';
        $targets = $post->targetsFor($audience);
        $webOnly = $post->hiddenNetworksFor($audience);
        $mediaUuids = ($mediaUuids ?? TargetMedia::publicIds([$post])) + $post->media->pluck('uuid', 'id')->all();

        return [
            'id' => $post->uuid,
            'brand_id' => $post->brand?->uuid,
            'brand_name' => $post->brand?->name,
            'text' => $post->text,
            'notes' => $post->notes, // internas: nunca se publican
            'campaign_id' => $post->campaign?->uuid,
            'campaign' => $post->campaign?->name,
            'status' => $post->statusFor($audience)->value,
            'scheduled_at_utc' => $post->scheduled_at?->copy()->utc()->toIso8601String(),
            'scheduled_at_local' => $post->scheduled_at?->copy()->setTimezone($tz)->format('Y-m-d\TH:i'),
            'timezone' => $tz,
            // Aprobacion (T-19): nulo = no requiere aprobacion.
            'approval_status' => $post->approval_status,
            'approval_comment' => $post->approval_comment,
            'series_id' => $post->series?->uuid,
            'editable' => $webOnly === [] && ! $targets->contains(fn (PostTarget $t) => $t->status->isInFlight() || $t->status->isFinal()),
            'media_ids' => $post->media->pluck('uuid')->values()->all(),
            'targets' => $targets->map(fn (PostTarget $t) => [
                'account_id' => $t->account?->uuid,
                'target_id' => $t->uuid,
                'network' => $t->network->value,
                'content_type' => $t->content_type->value,
                // `text` null = vinculado a la plantilla; `effective_text` es lo que realmente se publica en este destino.
                'text' => $t->text,
                'effective_text' => $t->text ?? $post->text,
                // Primer comentario (C-01b): su estado es independiente del estado de publicacion del destino.
                'first_comment' => $t->first_comment,
                'first_comment_status' => $t->first_comment_status?->value,
                'first_comment_error' => $t->first_comment_error,
                'first_comment_may_exist' => $t->first_comment_sent_at !== null, // se intento enviar: puede existir en la red aunque el estado sea fallido
                // Media del destino (T-17): `media` null = hereda la comun; `effective_media` es lo que realmente se publica (ids en orden con su alt y portada).
                'media' => TargetMedia::publicReferences($t->media, $mediaUuids),
                'effective_media' => TargetMedia::publicReferences(TargetMedia::effective($t, $post->media->pluck('id')->all()), $mediaUuids),
                'options' => $t->options ?? [],
                'status' => $t->status->value,
                'error_message' => $t->error_message,
                'may_be_published' => $t->mayBePublished(), // fallido, pero un envio pudo llegar a la red
                'status_note' => $t->status_note,
                'external_url' => $t->external_url,
                // Publicacion manual (T-19): `manual_pending` = vencido y avisado, a la espera de que el usuario lo marque como publicado.
                'manual' => (bool) $t->manual,
                'manual_pending' => $t->manual && $t->manual_notified_at !== null && ! $t->status->isFinal(),
            ])->values()->all(),
        ] + ($webOnly === [] ? [] : ['web_only_networks' => $webOnly]);
    }
}
