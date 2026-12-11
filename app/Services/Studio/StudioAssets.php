<?php

namespace App\Services\Studio;

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use App\Support\Ownership;
use Closure;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StudioAssets
{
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

    public function list(User $user, Brand $brand): Collection
    {
        $this->assertBrand($user, $brand);

        return StudioAsset::ownedBy($user->id)->where('brand_id', $brand->id)->with('media')->latest('id')->get()
            ->map(fn (StudioAsset $link) => $link->media)->filter(fn (?MediaAsset $m) => Ownership::matches($m, $user) && $m->isReady())->values();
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
        $this->assertBrand($user, $brand);
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return collect();
        }
        $links = StudioAsset::ownedBy($user->id)->where('brand_id', $brand->id)
            ->whereHas('media', fn ($query) => $query->whereIn('uuid', $ids))->with('media')->get();
        $media = $links->map(fn (StudioAsset $link) => $link->media)
            ->filter(fn (?MediaAsset $asset) => Ownership::matches($asset, $user) && $asset->isReady())->keyBy('uuid');
        Ownership::ensure($media->count() === count($ids));

        return $media;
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
    public function file(User $user, Brand $brand, string $uuid, ?string $range = null): StreamedResponse
    {
        $asset = $this->ownedByUuid($user, $brand, $uuid);
        $disk = Storage::disk($asset->disk);
        abort_unless($asset->path !== null && $disk->exists($asset->path), 404);
        $size = (int) $disk->size($asset->path);
        abort_unless($size > 0, 404);
        $start = 0;
        $end = $size - 1;
        $headers = ['Content-Type' => $asset->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store', 'Accept-Ranges' => 'bytes'];
        if ($range !== null) {
            if (preg_match('/^bytes=(\d*)-(\d*)$/D', trim($range), $matches) !== 1 || ($matches[1] === '' && $matches[2] === '')) {
                return response()->stream(static function (): void {}, 416, $headers + ['Content-Range' => 'bytes */'.$size]);
            }
            if ($matches[1] === '') {
                $length = (int) $matches[2];
                $start = max(0, $size - $length);
                if ($length <= 0) {
                    $start = $size;
                }
            } else {
                $start = (int) $matches[1];
                $end = $matches[2] === '' ? $end : min($end, (int) $matches[2]);
            }
            if ($start >= $size || $start > $end) {
                return response()->stream(static function (): void {}, 416, $headers + ['Content-Range' => 'bytes */'.$size]);
            }
            $headers['Content-Range'] = "bytes $start-$end/$size";
        }
        if ($disk instanceof AwsS3V3Adapter && $range !== null) {
            $result = $disk->getClient()->getObject(['Bucket' => config('filesystems.disks.'.$asset->disk.'.bucket'), 'Key' => $asset->path, 'Range' => "bytes=$start-$end"]);
            $stream = $result['Body']->detach();
        } else {
            $stream = $disk->readStream($asset->path);
            if (is_resource($stream) && $start > 0 && fseek($stream, $start) !== 0) {
                fclose($stream);
                abort(416, 'El almacenamiento no admite ese rango.');
            }
        }
        abort_unless(is_resource($stream), 404);
        $length = $end - $start + 1;
        $headers['Content-Length'] = (string) $length;

        return response()->stream(function () use ($stream, $length): void {
            try {
                $remaining = $length;
                while ($remaining > 0 && ! feof($stream)) {
                    $bytes = fread($stream, min(65536, $remaining));
                    if ($bytes === false || $bytes === '') {
                        break;
                    }
                    echo $bytes;
                    $remaining -= strlen($bytes);
                }
            } finally {
                fclose($stream);
            }
        }, $range === null ? 200 : 206, $headers);
    }

    public function assertBrand(User $user, Brand $brand): void
    {
        Ownership::assert($brand, $user);
    }
}
