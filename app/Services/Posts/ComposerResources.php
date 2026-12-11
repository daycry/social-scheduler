<?php

namespace App\Services\Posts;

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use App\Services\Studio\StudioAssets;
use App\Support\Ownership;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ComposerResources
{
    public function __construct(private readonly StudioAssets $resources) {}

    public function link(User $user, Brand $brand, string $uuid): array
    {
        Ownership::assert($brand, $user);

        $id = MediaAsset::ownedBy($user)->where('uuid', $uuid)->firstOrFail()->id;
        $asset = $this->resources->attach($user, $brand, $id, function (MediaAsset $asset) use ($brand) {
            Ownership::ensure($this->availability($brand, [$asset->id])->get($asset->id) !== false);
            if (! $this->supports($asset)) {
                throw ValidationException::withMessages(['media_id' => ['Elige una imagen o un vídeo listo.']]);
            }
        });

        return $this->resources->present($brand, $asset);
    }

    public function ordered(User $user, Brand $brand, array $ids): array
    {
        $media = $this->resources->many($user, $brand, $ids);

        return array_map(function ($uuid) use ($media) {
            $asset = $media->get($uuid);
            if (! $this->supports($asset)) {
                throw ValidationException::withMessages(['media_ids' => ['Solo puedes publicar imágenes y vídeos listos.']]);
            }

            return $asset->toPublicArray() + ['in_resources' => true, 'linkable' => true];
        }, $ids);
    }

    public function supports(MediaAsset $asset): bool
    {
        return $asset->isReady() && in_array($asset->kind, [MediaAsset::KIND_IMAGE, MediaAsset::KIND_VIDEO], true);
    }

    /** Por medio: true si está en esta marca, false si es exclusivo de otras, ausente si aún no tiene vínculos. */
    public function availability(Brand $brand, array $ids): Collection
    {
        return StudioAsset::ownedBy($brand->user_id)->whereIn('media_asset_id', $ids)
            ->toBase()->get(['media_asset_id', 'brand_id'])->groupBy('media_asset_id')
            ->map(fn (Collection $links) => $links->contains('brand_id', $brand->id));
    }

    public function validateSelection(Brand $brand, array $data, ?Post $existing): void
    {
        $fields = ['media' => $data['media'] ?? []];
        foreach ($data['targets'] ?? [] as $i => $target) {
            foreach ($target['media'] ?? [] as $j => $item) {
                $fields["targets.$i.media"][] = $item['id'];
                if (isset($item['cover_id'])) {
                    $fields["targets.$i.media.$j.cover_id"] = [$item['cover_id']];
                }
            }
        }
        $ids = collect($fields)->flatten()->unique()->values()->all();
        if ($ids === []) {
            return;
        }

        $foreign = $this->availability($brand, $ids)->filter(fn (bool $available) => ! $available)->keys();
        if ($foreign->isEmpty()) {
            return;
        }
        $restricted = $foreign->diff($existing?->attachedMediaIds() ?? []);
        $errors = [];
        foreach ($fields as $field => $references) {
            if ($restricted->intersect($references)->isNotEmpty()) {
                $errors[$field] = ['El archivo pertenece a los Recursos de otra marca. Elige un archivo de esta marca.'];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
