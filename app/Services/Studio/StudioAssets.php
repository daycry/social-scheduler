<?php

namespace App\Services\Studio;

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\Design;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use App\Services\MediaListing;
use App\Support\Ownership;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StudioAssets
{
    public function attachByUuid(User $user, Brand $brand, string $uuid): MediaAsset
    {
        return $this->attach($user, $brand, app(MediaListing::class)->owned($user, $uuid)->id);
    }

    public function attach(User $user, Brand $brand, int $mediaId, ?Closure $authorizeAsset = null): MediaAsset
    {
        $this->assertBrand($user, $brand);

        return DB::transaction(function () use ($user, $brand, $mediaId, $authorizeAsset) {
            $asset = MediaAsset::ownedBy($user->id)->lockForUpdate()->findOrFail($mediaId);
            $authorizeAsset?->__invoke($asset);
            if (! $this->linkIfSupported($user, $brand, $asset)) {
                throw ValidationException::withMessages(['media_id' => ['El archivo debe ser una imagen, vídeo o audio propio validado y listo.']]);
            }

            return $asset;
        }, attempts: 3);
    }

    /** Comparte en Recursos los medios admitidos de una copia entre marcas propias. */
    public function attachEligible(User $user, Brand $brand, array $mediaIds): void
    {
        $this->assertBrand($user, $brand);

        DB::transaction(function () use ($user, $brand, $mediaIds) {
            $assets = MediaAsset::ownedBy($user)->orderBy('id')->lockForUpdate()->findOrFail($mediaIds);
            foreach ($assets as $asset) {
                $this->linkIfSupported($user, $brand, $asset);
            }
        }, attempts: 3);
    }

    private function linkIfSupported(User $user, Brand $brand, MediaAsset $asset): bool
    {
        if (! $asset->isReady() || ! in_array($asset->kind, [MediaAsset::KIND_IMAGE, MediaAsset::KIND_VIDEO, MediaAsset::KIND_AUDIO], true)
            || ($asset->kind === MediaAsset::KIND_AUDIO && (! filled($asset->audio_codec) || ! is_finite((float) $asset->duration) || $asset->duration <= 0))) {
            return false;
        }

        StudioAsset::ownedBy($user)->firstOrCreate(['brand_id' => $brand->id, 'media_asset_id' => $asset->id], ['user_id' => $user->id]);

        return true;
    }

    public function owned(User $user, Brand $brand, int $mediaId): MediaAsset
    {
        $this->assertBrand($user, $brand);
        $link = StudioAsset::ownedBy($user->id)->where('brand_id', $brand->id)->where('media_asset_id', $mediaId)->with('media')->firstOrFail();
        Ownership::assert($link->media, $user);
        Ownership::ensure($link->media->isReady());

        return $link->media;
    }

    public function ownedByUuid(User $user, Brand $brand, string $uuid): MediaAsset
    {
        $asset = MediaAsset::ownedBy($user->id)->where('uuid', $uuid)->firstOrFail();

        return $this->owned($user, $brand, $asset->id);
    }

    /** Authorize exactly the requested resource UUIDs, regardless of scene size. */
    public function many(User $user, Brand $brand, array $ids): Collection
    {
        $media = $this->available($user, $brand, $ids);
        Ownership::ensure($media->count() === count(array_unique($ids)));

        return $media;
    }

    /** Recursos listos que siguen vinculados a la marca entre los UUID solicitados. */
    public function available(User $user, Brand $brand, array $ids): Collection
    {
        $this->assertBrand($user, $brand);
        if ($ids === []) {
            return collect();
        }
        $links = StudioAsset::ownedBy($user->id)->where('brand_id', $brand->id)
            ->whereHas('media', fn ($query) => $query->whereIn('uuid', $ids))->with('media')->get();

        return $links->map(fn (StudioAsset $link) => $link->media)
            ->filter(fn (?MediaAsset $asset) => Ownership::matches($asset, $user) && $asset->isReady())->keyBy('uuid');
    }

    public function presented(User $user, Brand $brand, Design $design, bool $api = false): array
    {
        $ids = StudioCollab::assetIds($design->document);
        $available = $this->available($user, $brand, $ids);
        $missing = array_values(array_diff($ids, $available->keys()->all()));
        if ($missing) {
            Log::warning('studio.design_assets_unavailable', ['design_id' => $design->uuid, 'brand_id' => $brand->uuid, 'media_ids' => $missing]);
        }

        return array_map(function (string $id) use ($available, $brand, $api) {
            $asset = $available->get($id);
            if (! $asset) {
                return ['id' => $id, 'unavailable' => true];
            }

            return $this->present($brand, $asset) + ($api ? ['file_url' => route('api.studio.assets.file', [$brand, $id], false)] : []);
        }, $ids);
    }

    public function page(User $user, Brand $brand, array $filters, bool $api, bool $allFolders = false): array
    {
        $this->assertBrand($user, $brand);
        $page = app(MediaListing::class)->page($user, limit: $filters['limit'] ?? null, cursor: $filters['cursor'] ?? null,
            web: true, kind: $filters['kind'] ?? null, filters: ['brand_id' => $brand->uuid, 'scope' => 'studio'] + $filters, allFolders: $allFolders);
        $assets = $page['media'];
        if ($api) {
            foreach ($assets as &$asset) {
                $asset['file_url'] = route('api.studio.assets.file', [$brand, $asset['id']], false);
            }
        }

        return ['assets' => $assets, 'has_more' => $page['has_more'], 'next_cursor' => $page['next_cursor']];
    }

    public function present(Brand $brand, MediaAsset $asset): array
    {
        return array_replace($asset->toPublicArray(), ['resource_thumbnail_url' => $asset->thumbnailUrl($brand), 'preview_url' => route('studio.assets.file', ['brand' => $brand->uuid, 'media' => $asset->uuid], absolute: false)])
            + ($asset->kind === MediaAsset::KIND_AUDIO ? ['audio_codec' => $asset->audio_codec] : [])
            + ($asset->source === 'ai' ? ['ai' => $this->aiMeta($asset)] : []);
    }

    /** Mantiene los vínculos hasta confirmar la transacción que guarda una revisión o encola una exportación. */
    public function lockReferences(int $ownerId, int $brandId, array $uuids, string $field): array
    {
        if ($uuids === []) {
            return [];
        }
        $links = StudioAsset::ownedBy($ownerId)->where('brand_id', $brandId)
            ->whereIn('media_asset_id', MediaAsset::ownedBy($ownerId)->whereIn('uuid', $uuids)->select('id'))
            ->orderBy('media_asset_id')->sharedLock()->pluck('media_asset_id');
        if ($links->count() !== count($uuids)) {
            throw ValidationException::withMessages([$field => ['El recurso ha dejado de estar disponible en esta marca.']]);
        }

        return $links->all();
    }

    /** Proveedor, modelo y prompt con los que se genero un recurso de IA (T-14); sin datos si el registro no es legible. */
    private function aiMeta(MediaAsset $asset): array
    {
        $meta = json_decode((string) $asset->source_ref, true);

        return is_array($meta) ? array_intersect_key($meta, array_flip(['provider', 'model', 'prompt'])) : [];
    }

    /** Same-origin private proxy works for local and R2 assets without exposing bucket credentials or relying on CORS. */
    public function file(User $user, Brand $brand, string $uuid, Request $request): StreamedResponse
    {
        $asset = $this->ownedByUuid($user, $brand, $uuid);
        abort_unless($asset->path !== null, 404);

        // Cada subida estrena ruta: la ruta identifica el contenido.
        return StudioFileResponse::make($request, $asset->disk, $asset->path, $asset->mime, hash('sha256', $asset->disk.'|'.$asset->path));
    }

    public function assertBrand(User $user, Brand $brand): void
    {
        Ownership::assert($brand, $user);
    }
}
