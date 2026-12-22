<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;

final class MediaTransfers
{
    public function download(User $owner, string $uuid): array
    {
        $asset = MediaAsset::ownedBy($owner)->where('uuid', $uuid)->first();
        abort_if($asset === null, 404, 'Recurso no encontrado.');
        abort_if($asset->status === MediaAsset::STATUS_PENDING, 409, 'El archivo está pendiente.');
        if (! $asset->isReady()) {
            throw new InvalidArgumentException($asset->error ?? 'El archivo no es válido.');
        }
        abort_unless($asset->disk && $asset->path, 404, 'Recurso no encontrado.');
        $disk = Storage::disk($asset->disk);
        abort_unless($disk->exists($asset->path), 404, 'Recurso no encontrado.');

        $minutes = max(1, (int) config('media.download_link_minutes'));
        $expires = now()->addMinutes($minutes);

        return [
            'id' => $asset->uuid,
            'name' => $asset->original_name,
            'mime' => $asset->mime,
            'size' => $asset->size ?? $asset->declared_size,
            'url' => $disk instanceof AwsS3V3Adapter
                ? $asset->downloadUrl($minutes)
                : $this->signedUrl('download', $owner, $asset, $expires),
            'expires_at' => $expires->toIso8601String(),
        ];
    }

    public function upload(User $owner, MediaAsset $asset, CarbonInterface $expires): array
    {
        return [
            'url' => $this->signedUrl('upload', $owner, $asset, $expires),
            'headers' => ['Content-Type' => $asset->mime],
        ];
    }

    private function signedUrl(string $action, User $owner, MediaAsset $asset, CarbonInterface $expires): string
    {
        return URL::temporarySignedRoute('api.transfers.'.$action, $expires, [
            'asset' => $asset->uuid,
            'owner' => $owner->uuid,
        ]);
    }
}
