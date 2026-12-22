<?php

namespace App\Services\Posts;

use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostTarget;
use App\Support\TargetMedia;

class ComposerPostDetails
{
    public function __construct(private readonly ComposerResources $resources) {}

    private function studioOriginUrl(Post $post): ?string
    {
        if ($post->design_export_id === null) {
            return null;
        }

        $designId = $post->designExport()->where('user_id', $post->user_id)->where('brand_id', $post->brand_id)
            ->whereHas('design', fn ($design) => $design->where('user_id', $post->user_id)
                ->where('brand_id', $post->brand_id)->whereNull('deleted_at'))
            ->with('design:id,uuid')->first()?->design?->uuid;

        return $designId === null ? null : route('studio.designs.edit', [
            'design' => $designId, 'brand_id' => $post->brand?->uuid, 'post_id' => $post->uuid,
        ]);
    }

    /** @return array<string, mixed> */
    public function present(Post $post): array
    {
        $brand = $post->brand;
        $post->loadMissing(['targets.account', 'targets.mediaItems', 'campaign', 'series']);
        $targets = $post->targets;
        $assets = MediaAsset::ownedBy($post->user_id)
            ->whereIn('id', $targets->flatMap(fn (PostTarget $t) => collect($t->media ?? [])->flatMap(fn ($m) => [$m['id'], $m['cover_id']]))->filter()->unique())->get();
        $mediaUuids = $assets->pluck('uuid', 'id')->all();

        $media = $post->media()->ownedBy($post->user_id)->get();
        $available = $this->resources->availability($brand, $media->merge($assets)->modelKeys());
        $present = fn (MediaAsset $asset) => $asset->toPublicArray() + [
            'in_resources' => $available->get($asset->id) === true,
            'linkable' => $available->get($asset->id) !== false && $this->resources->supports($asset),
        ];

        return [
            'id' => $post->uuid,
            'text' => $post->text,
            'notes' => $post->notes,
            'campaign_id' => $post->campaign?->uuid,
            'approval_status' => $post->approval_status,
            'approval_comment' => $post->approval_comment,
            'series_id' => $post->series?->uuid,
            'studio_origin_url' => $this->studioOriginUrl($post),
            'status' => $post->status->value,
            'status_label' => $post->status->label(),
            // Valor de <input type="datetime-local"> en la zona de la marca.
            'scheduled_at' => $post->scheduled_at?->copy()->setTimezone($brand->timezone ?: 'UTC')->format('Y-m-d\TH:i'),
            'editable' => ! $targets->contains(fn (PostTarget $t) => $t->status->isInFlight() || $t->status->isFinal()),
            'media' => $media->map($present)->values(),
            // Archivos que usa la media propia de algun destino (y sus portadas): el cliente los resuelve por id para mostrarlos (T-17).
            'target_media_assets' => $assets->map($present)->values(),
            'targets' => $targets->map(fn (PostTarget $t) => [
                'id' => $t->uuid,
                'account_id' => $t->account?->uuid,
                'content_type' => $t->content_type->value,
                'text' => $t->text, // texto propio del destino (null = vinculado a la plantilla)
                'manual' => (bool) $t->manual, // publicacion manual (T-19): no se envia a la red
                'media' => TargetMedia::publicReferences($t->media, $mediaUuids), // media propia del destino: null = hereda la comun; lista {id, alt, cover_id} (T-17)
                'options' => $t->options ?? new \stdClass,
                'status' => $t->status->value,
                'status_label' => $t->status->label(),
                'error_message' => $t->error_message,
                'may_be_published' => $t->mayBePublished(), // fallido, pero un envio pudo llegar a la red
                'status_note' => $t->status_note,
                'external_url' => $t->external_url,
                // Primer comentario (C-01b) y su estado, independiente del estado de publicacion.
                'first_comment' => $t->first_comment,
                'first_comment_status' => $t->first_comment_status?->value,
                'first_comment_status_label' => $t->first_comment_status?->label(),
                'first_comment_error' => $t->first_comment_error,
                'first_comment_may_exist' => $t->first_comment_sent_at !== null,
            ])->values(),
        ];
    }
}
