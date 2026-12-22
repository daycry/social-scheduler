<?php

namespace App\Services;

use App\Analytics\DashboardSnapshotCache;
use App\Connectors\Exceptions\QuotaExceededException;
use App\Connectors\Google\YouTubeComments;
use App\Connectors\Google\YouTubeResourceReader;
use App\Connectors\Network;
use App\Enums\ContentType;
use App\Enums\PostStatus;
use App\Jobs\VerifyYouTubeResources;
use App\Models\Competitor;
use App\Models\CompetitorPost;
use App\Models\CompetitorSnapshot;
use App\Models\InboxComment;
use App\Models\PostMetricSnapshot;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class YouTubeRetentionService
{
    private const REVIEW_DAYS = 25;

    private const MAX_DAYS = 29;

    public function __construct(private YouTubeDataService $data, private YouTubeResourceReader $reader) {}

    /** Número de fallos de cuenta o de despacho. Solo una pasada completa actualiza la marca de salud. */
    public function sweep(): int
    {
        DB::table('youtube_retention_status')->where('id', 1)->whereNull('first_sweep_at')->update(['first_sweep_at' => now('UTC')]);
        $failed = 0;
        $expiryEnabled = $this->expiryEnabled();
        // La FK puede quedar a NULL al eliminar físicamente una conexión. No hay una concesión a la que atribuir estos datos.
        if ($expiryEnabled) {
            Competitor::withoutUserScope()->where('network', Network::YouTube)->whereNull('social_account_id')
                ->eachById(function (Competitor $orphan) {
                    $removed = Competitor::ownedBy($orphan->user_id)->whereKey($orphan->id)->whereNull('social_account_id')->delete();
                    if ($removed) {
                        DashboardSnapshotCache::invalidateAfterCommit($orphan->brand_id);
                        Log::notice('youtube.retention_removed', ['resource' => 'unattributed_competitor', 'competitor_id' => $orphan->id]);
                    }
                });
        }
        SocialAccount::withoutUserScope()->where('network', Network::YouTube)->where('external_id', 'not like', 'revoked:%')
            ->eachById(function (SocialAccount $account) use (&$failed, $expiryEnabled) {
                try {
                    $failed += $this->sweepAccount($account, $expiryEnabled);
                } catch (Throwable $e) {
                    $failed++;
                    report($e);
                    Log::error('youtube.retention_account_failed', ['account_id' => $account->id, 'exception' => $e::class]);
                }
            });
        if ($failed === 0) {
            DB::table('youtube_retention_status')->where('id', 1)->update(['completed_at' => now('UTC')]);
        }

        return $failed;
    }

    private function expiryEnabled(): bool
    {
        return DB::table('youtube_retention_status')->where('id', 1)->where('first_sweep_at', '<=', now('UTC')->subDays(5))->exists();
    }

    private function sweepAccount(SocialAccount $account, bool $expiryEnabled): int
    {
        if (! $this->checkConsent($account, $expiryEnabled)) {
            return 0;
        }
        if ($expiryEnabled) {
            YouTubeDataService::whileAuthorized($account, function (SocialAccount $current) {
                $count = $this->data->expireDiagnostics($current, $this->cutoff(self::MAX_DAYS));
                if ($count) {
                    $this->notice($current, 'publishing', $count);
                }
            });
            $this->expireCompetitors($account);
        }

        $failed = 0;
        foreach (['channels', 'videos', 'comments'] as $resource) {
            $this->due($account, $resource)->select('id')->chunkById(50, function ($rows) use ($account, $resource, $expiryEnabled, &$failed) {
                $ids = $rows->modelKeys();
                $pending = $expiryEnabled ? $this->expire($account, $resource, $ids) : $ids;
                if ($pending === []) {
                    return;
                }
                try {
                    VerifyYouTubeResources::dispatch($account->id, (int) $account->consent_generation, $resource, $pending);
                } catch (Throwable $e) {
                    $failed++;
                    Log::notice('youtube.retention_dispatch_failed', ['account_id' => $account->id, 'resource' => $resource, 'exception' => $e::class]);
                }
            });
        }

        return $failed;
    }

    private function checkConsent(SocialAccount $account, bool $expiryEnabled): bool
    {
        return DB::transaction(function () use ($account, $expiryEnabled) {
            $current = SocialAccount::ownedBy($account->user_id)->lockForUpdate()->find($account->id);
            if (! $current || str_starts_with($current->external_id, 'revoked:')) {
                return false;
            }
            // III.E.4.b: la renovación OAuth existente acredita la autorización del histórico de Analytics
            // y de las estadísticas propias. Los snapshots de un vídeo requieren además su existencia.
            $consent = $current->last_refreshed_at ?? $current->connected_at;
            if ($current->status === SocialAccount::STATUS_DISCONNECTED || ($expiryEnabled && ($consent === null || $consent->lte($this->cutoff(self::MAX_DAYS))))) {
                if ($current->status === SocialAccount::STATUS_DISCONNECTED) {
                    $this->data->purge($current, 'legacy_disconnected');
                } else {
                    $this->data->requireNewConsent($current, 'consent_expired');
                }
                $this->notice($current, 'consent', 1);

                return false;
            }

            return true;
        });
    }

    private function cutoff(int $days): CarbonInterface
    {
        return now('UTC')->subDays($days)->endOfDay();
    }

    private function due(SocialAccount $account, string $resource, int $days = self::REVIEW_DAYS): Builder
    {
        $owned = fn (string $class) => $class::ownedBy($account->user_id)->where('social_account_id', $account->id)->where('network', Network::YouTube);
        $query = match ($resource) {
            'channels' => SocialAccount::ownedBy($account->user_id)->whereKey($account->id),
            'comments' => $owned(InboxComment::class),
            'videos' => $owned(PostTarget::class)->without('mediaItems')
                ->whereNotIn('status', array_filter(PostStatus::cases(), fn (PostStatus $s) => $s === PostStatus::Scheduled || $s->isInFlight()))
                ->where(function ($q) use ($account) {
                    $q->whereNotNull('external_id')->orWhereNotNull('external_reference')
                        ->orWhereNotNull('first_comment_external_id')->orWhereNotNull('first_comment_error')->orWhereNotNull('status_note')
                        ->orWhere(fn ($progress) => $progress->whereNotNull('progress')->whereNull('progress->reconcile->progress->require_complete_lookup'))
                        ->orWhere(fn ($error) => $error->whereNotNull('error_message')
                            ->where(fn ($code) => $code->whereNull('error_code')->orWhere('error_code', '!=', 'youtube_consentimiento_retirado')))
                        ->orWhere(fn ($url) => $url->where('manual', false)->whereNotNull('external_url'))
                        ->orWhereIn('id', PostMetricSnapshot::ownedBy($account->user_id)->where('social_account_id', $account->id)->select('post_target_id'));
                }),
        };

        // Filas anteriores o importadas: la creación es un límite conservador; updated_at incluye ediciones locales.
        return $query->where(function ($q) use ($days) {
            $q->where('youtube_verified_at', '<=', $this->cutoff($days))->orWhere(fn ($legacy) => $legacy->whereNull('youtube_verified_at')
                ->where(fn ($origin) => $origin->whereNull('created_at')->orWhere('created_at', '<=', $this->cutoff($days))));
        });
    }

    public function verify(int $accountId, int $generation, string $resource, array $ids): void
    {
        $account = SocialAccount::withoutUserScope()->where('network', Network::YouTube)->find($accountId);
        $expiryEnabled = $this->expiryEnabled();
        if (! $account || (int) $account->consent_generation !== $generation || ! $this->checkConsent($account, $expiryEnabled)) {
            return;
        }
        if ($expiryEnabled) {
            $this->expire($account, $resource, $ids);
        }
        // Los diagnósticos sin ID no pueden comprobarse con una lista. Caducan localmente.
        $rows = $this->due($account, $resource)->whereKey($ids)->whereNotNull('external_id')->get();
        if ($rows->isEmpty()) {
            return;
        }

        try {
            $items = $this->reader->fetch($account, $resource, $rows);
            if ($items === null) {
                // El 404 del lote no identifica el recurso ausente. Cada mitad tiene su propio tiempo de worker.
                foreach ($rows->chunk((int) ceil($rows->count() / 2)) as $half) {
                    VerifyYouTubeResources::dispatch($accountId, $generation, $resource, $half->modelKeys());
                }

                return;
            }
        } catch (QuotaExceededException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::notice('youtube.retention_check_failed', ['account_id' => $account->id, 'resource' => $resource, 'exception' => $e::class]);

            return;
        }

        $observed = $rows->keyBy('id');
        YouTubeDataService::whileAuthorized($account, function (SocialAccount $current) use ($resource, $observed, $items) {
            $removed = collect();
            foreach ($this->due($current, $resource)->whereKey($observed->modelKeys())->lockForUpdate()->get() as $row) {
                if ($observed[$row->id]->external_id !== $row->external_id) {
                    continue;
                }
                $item = $resource === 'channels'
                    ? $items->first(fn ($item) => $current->external_id === $item['id'])
                    : $items->get($row->external_id);
                if ($item === null || ($resource === 'videos' && (($item['status']['uploadStatus'] ?? null) === 'deleted'
                    || $current->external_id !== $item['snippet']['channelId']))) {
                    $removed->push($row);

                    continue;
                }
                $attributes = match ($resource) {
                    'channels' => ['external_id' => $item['id'], 'name' => $item['snippet']['title'] ?? 'Canal de YouTube', 'username' => $item['snippet']['customUrl'] ?? null],
                    'videos' => [
                        'external_reference' => null, 'status_note' => null, 'progress' => null, 'error_message' => null, 'error_code' => null, 'first_comment_external_id' => null, 'first_comment_error' => null,
                    ] + ($row->manual ? [] : ['external_url' => $row->content_type === ContentType::YouTubeShort
                        ? 'https://www.youtube.com/shorts/'.$row->external_id : 'https://www.youtube.com/watch?v='.$row->external_id]),
                    'comments' => app(YouTubeComments::class)->normalize($current, $item, $item['snippet']['parentId'] ?? null)
                        + (isset($item['snippet']['videoId']) ? ['post_external_id' => $item['snippet']['videoId']] : []),
                };
                $row->forceFill($attributes + ['youtube_verified_at' => now()])->save();
            }
            if ($removed->isNotEmpty()) {
                $this->remove($current, $resource, $removed);
                $this->notice($current, $resource, $removed->count());
            }
        });
    }

    /** IDs del lote que aún pueden verificarse. El job relee sus estados antes de consultar la API. */
    private function expire(SocialAccount $account, string $resource, array $ids): array
    {
        return YouTubeDataService::whileAuthorized($account, function (SocialAccount $current) use ($resource, $ids) {
            $rows = $this->due($current, $resource, self::MAX_DAYS)->whereKey($ids)->lockForUpdate()->get();
            if ($resource === 'channels') {
                // OAuth acredita la conexión. Solo caducan los metadatos de perfil sin refrescar.
                foreach ($rows as $row) {
                    $row->forceFill(['name' => 'Canal de YouTube', 'username' => null])->save();
                }
            } elseif ($rows->isNotEmpty()) {
                $this->remove($current, $resource, $rows);
                $this->notice($current, $resource, $rows->count());

                return array_values(array_diff($ids, $rows->modelKeys()));
            }

            return $ids;
        }) ?? [];
    }

    private function remove(SocialAccount $account, string $resource, Collection $rows): void
    {
        if ($resource === 'channels') {
            $this->data->requireNewConsent($account, 'channel_missing');
        } elseif ($resource === 'comments') {
            foreach ($rows as $comment) {
                $comment->delete();
            }
            if ($rows->contains('is_own', true)) {
                $this->data->withdrawExports($account);
            }
        } else {
            $this->data->removeVideos($account, $rows);
        }
    }

    private function expireCompetitors(SocialAccount $account): void
    {
        YouTubeDataService::whileAuthorized($account, function (SocialAccount $current) {
            $profiles = Competitor::ownedBy($current->user_id)->where('network', Network::YouTube)->where('social_account_id', $current->id);
            $deadline = $this->cutoff(self::MAX_DAYS);
            $count = 0;
            $profiles->select('id')->chunkById(100, function ($batch) use ($profiles, $current, $deadline, &$count) {
                $ids = $batch->modelKeys();
                // Leer una cifra actual de un tercero no verifica su cifra histórica.
                $count += CompetitorSnapshot::ownedBy($current->user_id)->whereIn('competitor_id', $ids)->where('date', '<=', $deadline->toDateString())->delete();
                $count += CompetitorPost::ownedBy($current->user_id)->whereIn('competitor_id', $ids)
                    ->where(fn ($q) => $q->whereNull('updated_at')->orWhere('updated_at', '<=', $deadline))->delete();
                $count += (clone $profiles)->whereKey($ids)->whereRaw("COALESCE(youtube_verified_at, created_at, '1970-01-01') <= ?", [$deadline])->delete();
            });
            if ($count) {
                $this->data->withdrawCompetitorReports($current, $deadline);
                $this->notice($current, 'competitors', $count);
            }
        });
    }

    private function notice(SocialAccount $account, string $resource, int $count): void
    {
        Log::notice('youtube.retention_removed', ['account_id' => $account->id, 'resource' => $resource, 'count' => $count]);
    }
}
