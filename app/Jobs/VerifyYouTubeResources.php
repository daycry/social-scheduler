<?php

namespace App\Jobs;

use App\Connectors\Exceptions\QuotaExceededException;
use App\Connectors\Google\YouTubeQuota;
use App\Jobs\Concerns\ReleasesWithinTries;
use App\Services\YouTubeRetentionService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class VerifyYouTubeResources implements ShouldBeUnique, ShouldQueue
{
    use Queueable, ReleasesWithinTries;

    public int $uniqueFor = 86400;

    public int $timeout = 90;

    // La espera por cuota puede abarcar varios reinicios diarios antes del vencimiento local.
    public int $tries = 6;

    /** Solo claves locales. Un trabajo retrasado relee la concesión y las fechas. */
    public function __construct(public readonly int $accountId, public readonly int $generation, public readonly string $resource, public readonly array $ids)
    {
        $this->onQueue((string) config('social.analytics.queue', 'metrics'));
    }

    public function uniqueId(): string
    {
        $ids = $this->ids;
        sort($ids, SORT_NUMERIC);

        return hash('sha256', json_encode([$this->accountId, $this->generation, $this->resource, $ids], JSON_THROW_ON_ERROR));
    }

    public function handle(YouTubeRetentionService $service): void
    {
        try {
            $service->verify($this->accountId, $this->generation, $this->resource, $this->ids);
        } catch (QuotaExceededException $e) {
            $this->retryLater($this->secondsUntil($e->retryAt ?? app(YouTubeQuota::class)->resetsAt()));
        }
    }
}
