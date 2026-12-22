<?php

namespace App\Services\Media;

use App\Models\Brand;
use App\Models\User;
use App\Services\MediaListing;
use App\Services\MediaUploadService;
use App\Services\Studio\StudioAudio;
use App\Support\Ownership;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class ResourceUploads
{
    public function __construct(private MediaUploadService $uploads, private ResourceLibrary $library, private MediaTransfers $transfers) {}

    public function start(User $user, Brand $brand, array $data, bool $web): array
    {
        Ownership::assert($brand, $user);
        $folder = $this->library->destination($brand, $data['folder_id'] ?? null);
        try {
            ['asset' => $asset, 'upload' => $upload, 'expires_at' => $expires] = $this->uploads->initiate($user, $data['name'], StudioAudio::canonicalMime($data['mime']), $data['size'], resource: true);
        } catch (InvalidArgumentException $error) {
            throw ValidationException::withMessages(['size' => [$error->getMessage()]]);
        }
        $prefix = $web ? '' : 'api.';
        if ($web && $upload['mode'] === 'local') {
            $upload['url'] = route('media.upload', $asset, absolute: false);
        }
        if (! $web) {
            $upload['expires_at'] = $expires->toIso8601String();
            if ($upload['mode'] !== 'multipart') {
                $upload['method'] = 'PUT';
            }
            if ($upload['mode'] === 'local') {
                $upload += $this->transfers->upload($user, $asset, $expires);
            }
        }

        return [
            'id' => $asset->uuid, 'asset' => MediaListing::present($asset, $web), 'upload' => $upload,
            'complete_url' => route($prefix.'media.complete', $asset, absolute: false),
            'attach' => ['action' => 'attach', 'media_id' => $asset->uuid, 'parent_id' => $folder?->uuid],
        ];
    }

    /** @param list<array{number: int, etag: string}> $parts */
    public function complete(User $user, string $uuid, array $parts): array
    {
        $asset = app(MediaListing::class)->owned($user, $uuid);
        $asset = $this->uploads->completeClientUpload($asset, $parts);
        if (! $asset->isReady()) {
            throw new InvalidArgumentException($asset->error ?? 'El archivo no es válido.');
        }

        return ['id' => $asset->uuid, 'asset' => MediaListing::present($asset)];
    }
}
