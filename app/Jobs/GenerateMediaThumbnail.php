<?php

namespace App\Jobs;

use App\Models\MediaAsset;
use App\Services\Media\MediaThumbnails;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class GenerateMediaThumbnail implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $assetId)
    {
        $this->onQueue((string) config('queue.map.media'));
    }

    public function uniqueId(): string
    {
        return (string) $this->assetId;
    }

    public function handle(MediaThumbnails $thumbnails): void
    {
        $asset = MediaAsset::withoutUserScope()->find($this->assetId);
        if (! $asset?->isReady() || $asset->thumbnail_etag !== null) {
            return;
        }
        try {
            $thumbnails->generate($asset);
        } catch (Throwable $failure) {
            MediaAsset::ownedBy($asset->user_id)->whereKey($asset->id)->whereNull('thumbnail_etag')
                ->toBase()->update(['thumbnail_failed_at' => now()]);
            Log::warning('media.thumbnail_failed', ['media_id' => $this->assetId, 'exception' => $failure::class, 'code' => $failure->getCode(), 'message' => mb_substr($failure->getMessage(), 0, 500)]);
        }
    }
}
