<?php

namespace App\Services;

use App\Analytics\DashboardSnapshotCache;
use App\Connectors\Google\YouTubeResumableUpload;
use App\Connectors\Network;
use App\Enums\PostStatus;
use App\Jobs\DeleteWithdrawnArtifact;
use App\Models\AccountSnapshot;
use App\Models\Brand;
use App\Models\Competitor;
use App\Models\DataExport;
use App\Models\Goal;
use App\Models\GoalAlertEvent;
use App\Models\InboxComment;
use App\Models\PostMetricSnapshot;
use App\Models\PostTarget;
use App\Models\PublishAttempt;
use App\Models\Report;
use App\Models\SocialAccount;
use App\Notifications\ConnectionExpiring;
use App\Notifications\FirstCommentFailed;
use App\Notifications\PublishFailed;
use App\Notifications\ReconnectRequired;
use App\Services\Export\FullExport;
use App\Services\Posts\PostTransitions;
use App\Services\Reports\ReportBlocks;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

final class YouTubeDataService
{
    /** Identificador local para volver a asociar las programaciones al autorizar el mismo canal. */
    public static function disconnectedKey(int $brandId, string $channelId): string
    {
        return 'revoked:'.hash_hmac('sha256', $brandId.':'.$channelId, config('app.key'));
    }

    /** Serializa la escritura de una respuesta con la retirada del consentimiento. La red ya respondió. */
    public static function whileAuthorized(?SocialAccount $observed, Closure $write): mixed
    {
        if ($observed?->network !== Network::YouTube) {
            return $write();
        }

        return DB::transaction(function () use ($observed, $write) {
            $current = SocialAccount::ownedBy($observed->user_id)->lockForUpdate()->find($observed->id);
            if ($current === null || $current->status === SocialAccount::STATUS_DISCONNECTED || (int) $current->consent_generation !== (int) $observed->consent_generation) {
                Log::notice('youtube.consent_write_discarded', ['account_id' => $observed->id]);

                return null;
            }

            return $write($current);
        });
    }

    /** Una respuesta de Analytics o del buzón puede llegar después del borrado del vídeo, con el consentimiento aún vigente. */
    public static function whileVideoExists(SocialAccount $account, PostTarget $target, Closure $write): mixed
    {
        return self::whileAuthorized($account, function () use ($account, $target, $write) {
            if ($account->network === Network::YouTube && ! PostTarget::ownedBy($account->user_id)->whereKey($target->id)
                ->where('social_account_id', $account->id)->where('external_id', $target->external_id)->exists()) {
                Log::notice('youtube.video_write_discarded', ['target_id' => $target->id]);

                return null;
            }

            return $write();
        });
    }

    /** Se invoca bajo el bloqueo de la cuenta cuando ya no se puede acreditar su autorización. */
    public function requireNewConsent(SocialAccount $account, string $reason): void
    {
        $this->purge($account, $reason);
        app(SocialAccountService::class)->markRequiresReconnection($account, 'Reconecta el canal para volver a verificar la autorización de YouTube.');
    }

    /** Se invoca en la transacción que bloquea la cuenta y cambia su estado. */
    public function purge(SocialAccount $account, string $trigger): void
    {
        if ($account->network !== Network::YouTube || str_starts_with($account->external_id, 'revoked:')) {
            return;
        }

        $userId = $account->user_id;
        foreach ([AccountSnapshot::class, PostMetricSnapshot::class, InboxComment::class] as $model) {
            $model::ownedBy($userId)->where('social_account_id', $account->id)->delete();
        }
        // Las FK eliminan estadísticas, vídeos públicos y filas dependientes del buzón.
        Competitor::ownedBy($userId)->where('brand_id', $account->brand_id)->where('network', Network::YouTube)
            ->where('social_account_id', $account->id)->delete();

        $targets = PostTarget::ownedBy($userId)->where('social_account_id', $account->id);
        $goals = Goal::ownedBy($userId)->where('brand_id', $account->brand_id)->whereIn('kind', ['milestone', 'drop'])
            ->where('social_account_id', $account->id);
        $goals->update(['last_value' => null, 'last_period' => null, 'last_evaluated_at' => null, 'last_expires_at' => null]);
        GoalAlertEvent::ownedBy($userId)->whereIn('goal_id', (clone $goals)->select('id'))->delete();
        $account->user->notifications()->where(function ($q) use ($account, $goals, $targets) {
            $q->where('data->social_account_id', $account->uuid)
                ->orWhereIn('data->post_target_id', (clone $targets)->select('uuid'))
                ->orWhereIn('data->goal_id', (clone $goals)->select('uuid'));
        })->delete();
        PublishAttempt::ownedBy($userId)->whereIn('post_target_id', (clone $targets)->select('id'))
            ->update(['error_code' => null, 'message' => null]);
        $targets->lockForUpdate()->eachById(fn (PostTarget $target) => $this->purgeTarget($target));

        DashboardSnapshotCache::invalidateAfterCommit($account->brand_id);
        $this->withdrawReports($this->channelReports($account));
        $this->withdrawExports($account);

        $account->forceFill([
            'name' => 'Canal de YouTube desconectado ('.substr($account->uuid, -8).')', 'username' => null, 'external_id' => self::disconnectedKey($account->brand_id, $account->external_id),
            'access_token' => null, 'refresh_token' => null, 'scopes' => null, 'meta' => null,
            'consent_generation' => (int) $account->consent_generation + 1,
            'youtube_verified_at' => null, 'token_expires_at' => null, 'refresh_expires_at' => null, 'data_access_expires_at' => null,
        ])->save();
        DB::afterCommit(fn () => Log::notice('youtube.consent_purged', ['account_id' => $account->id, 'trigger' => $trigger]));
    }

    private function purgeTarget(PostTarget $target): void
    {
        DB::afterCommit(fn () => YouTubeResumableUpload::forgetSession($target->id));
        $attributes = [
            'youtube_verified_at' => null, 'external_id' => null, 'external_reference' => null, 'progress' => null,
            'status_note' => null, 'error_code' => null, 'error_message' => null,
            'first_comment_external_id' => null, 'first_comment_error' => null,
        ];
        if (! $target->manual) {
            $attributes['external_url'] = null;
        }
        $reconcile = $target->progress['reconcile'] ?? [];
        $inFlight = $target->status->isInFlight();
        if ($inFlight || $reconcile !== [] || $target->external_reference !== null) {
            // Solo quedan datos locales: etiqueta del destino (derivada de su PK) y ventana del primer intento.
            $since = app(PublishRequestFactory::class)->searchWindowStart($target, $target->post?->scheduled_at ?? $target->created_at);
            $attributes['progress'] = ['reconcile' => ['pending' => true, 'since' => $reconcile['since'] ?? $since?->toIso8601String(),
                'progress' => ['require_complete_lookup' => true]]];
        }
        if ($inFlight || ($reconcile['progress']['require_complete_lookup'] ?? false)) {
            $attributes['error_code'] = 'youtube_consentimiento_retirado';
            $attributes['error_message'] = 'Comprueba en YouTube si el vídeo llegó a publicarse antes de reintentar';
            $attributes['next_attempt_at'] = null;
        }
        if ($inFlight) {
            app(PostTransitions::class)->transition($target, PostStatus::Failed, $attributes);
        } else {
            $target->forceFill($attributes)->save();
        }
    }

    /** Detalles remotos que no se pueden reconstruir con videos.list. Se conserva el historial local de intentos. */
    public function expireDiagnostics(SocialAccount $account, CarbonInterface $deadline): int
    {
        $targets = PostTarget::ownedBy($account->user_id)->where('social_account_id', $account->id);
        $count = PublishAttempt::ownedBy($account->user_id)->whereIn('post_target_id', (clone $targets)->select('id'))
            ->where(fn ($q) => $q->whereNotNull('message')->orWhereNotNull('error_code'))
            ->whereRaw('COALESCE(finished_at, started_at, created_at) <= ?', [$deadline])
            ->update(['message' => null, 'error_code' => null]);

        return $count + $this->apiNotifications($account)->where('created_at', '<=', $deadline)
            ->where(fn ($q) => $q->where('data->social_account_id', $account->uuid)
                ->orWhereIn('data->post_target_id', $targets->select('uuid')))->delete();
    }

    /** Los avisos de publicación y conexión copian el nombre de perfil. Otros avisos usan solo referencias locales. */
    private function apiNotifications(SocialAccount $account): Builder
    {
        return $account->user->notifications()->getQuery()
            ->whereIn('type', [PublishFailed::class, FirstCommentFailed::class, ConnectionExpiring::class, ReconnectRequired::class])
            ->where(fn ($payload) => $payload->whereNotIn('data->account_name', ['Canal de YouTube', 'cuenta eliminada'])
                ->orWhereIn('data->error_code', ['rechazada', 'permisos', 'youtube_no_disponible'])
                ->orWhereNotNull('data->expires_at'));
    }

    /** Se ejecuta bajo el bloqueo de la cuenta tanto al vencer como al confirmar una ausencia. */
    public function removeVideos(SocialAccount $account, Collection $targets): void
    {
        $videos = collect();
        $removedOwnComments = false;
        foreach ($targets as $target) {
            $snapshots = PostMetricSnapshot::ownedBy($account->user_id)->where('social_account_id', $account->id)->where('post_target_id', $target->id)->delete();
            $comments = InboxComment::ownedBy($account->user_id)->where('social_account_id', $account->id)
                ->where(fn ($q) => $q->where('post_target_id', $target->id)
                    ->when($target->external_id !== null, fn ($q) => $q->orWhere('post_external_id', $target->external_id)));
            $removedOwnComments = $removedOwnComments || (clone $comments)->where('is_own', true)->exists();
            $comments->delete();
            PublishAttempt::ownedBy($account->user_id)->where('post_target_id', $target->id)->update(['error_code' => null, 'message' => null]);
            $this->apiNotifications($account)->where('data->post_target_id', $target->uuid)->delete();
            if ($target->external_id !== null || $snapshots > 0 || (! $target->manual && $target->external_url !== null)) {
                $videos->push($target);
            }
            $this->purgeTarget($target);
        }

        if ($videos->isNotEmpty()) {
            $this->withdrawVideoReports($account, $videos);
        }
        if ($videos->isNotEmpty() || $removedOwnComments) {
            $this->withdrawExports($account);
        }
    }

    private function includesChannel(SocialAccount $account): Closure
    {
        // Las reautorizaciones antiguas sobrescribían connected_at en la misma fila.
        $linkedAt = collect([$account->created_at, $account->connected_at])->min();

        return function (Builder $query) use ($account, $linkedAt): void {
            $query->whereJsonContains('source_account_ids', $account->id);
            if ($linkedAt !== null) {
                $query->orWhere(fn ($legacy) => $legacy->whereNull('source_account_ids')->where('created_at', '>=', $linkedAt)
                    ->where(fn ($generated) => $generated->whereNotNull('path')->orWhereIn('status', ['processing', 'ready'])));
            }
        };
    }

    private function channelReports(SocialAccount $account): Builder
    {
        return Report::ownedBy($account->user_id)->where('brand_id', $account->brand_id)->where($this->includesChannel($account));
    }

    public function withdrawCompetitorReports(SocialAccount $account, CarbonInterface $deadline): void
    {
        DashboardSnapshotCache::invalidateAfterCommit($account->brand_id);
        $this->withdrawReports($this->channelReports($account)
            ->where('competitor_network', Network::YouTube->value)->whereDate('from', '<=', $deadline));
    }

    private function withdrawVideoReports(SocialAccount $account, Collection $videos): void
    {
        DashboardSnapshotCache::invalidateAfterCommit($account->brand_id);
        $timezone = Brand::ownedBy($account->user_id)->whereKey($account->brand_id)->value('timezone');
        $dates = $videos->pluck('published_at')->filter()->map(fn ($time) => $time->copy()->setTimezone($timezone ?? 'UTC')->toDateString())->unique();
        $reports = $this->channelReports($account)->where(function ($query) use ($videos, $dates) {
            foreach ($videos as $video) {
                $query->orWhereJsonContains('highlight_target_uuids', $video->uuid);
            }
            // Antes de registrar los destacados solo conocemos el canal, el bloque y el día local.
            if ($dates->isNotEmpty()) {
                $query->orWhere(function ($legacy) use ($dates) {
                    $legacy->whereNull('highlight_target_uuids')
                        ->where(function ($period) use ($dates) {
                            foreach ($dates as $date) {
                                $period->orWhere(fn ($range) => $range->whereDate('from', '<=', $date)->whereDate('to', '>=', $date));
                            }
                        });
                });
            }
        });
        $this->withdrawReports($reports, fn (Report $report) => $report->highlight_target_uuids !== null || $report->blocks === null
            || in_array(ReportBlocks::TOP_POSTS, array_column($report->blocks, 'type'), true));
    }

    private function withdrawReports(Builder $reports, ?Closure $includesVideo = null): void
    {
        $reports->lockForUpdate()->eachById(function (Report $report) use ($includesVideo) {
            if ($includesVideo && ! $includesVideo($report)) {
                return;
            }
            $path = $report->path;
            DB::afterCommit(fn () => $this->deleteFile(config('filesystems.media'), $path));
            $report->path = null;
            $report->delete();
        });
    }

    public function withdrawExports(SocialAccount $account): void
    {
        // Un ZIP completo contiene todas las marcas del titular.
        DataExport::ownedBy($account->user_id)->where($this->includesChannel($account))->lockForUpdate()->eachById(function (DataExport $export) {
            $path = $export->path;
            DB::afterCommit(fn () => $this->deleteFile(config('exports.disk'), $path));
            if ($export->in_progress) {
                app(FullExport::class)->cancelForSourceChange($export);

                return;
            }
            $export->forceFill(['status' => DataExport::STATUS_EXPIRED, 'path' => null, 'size' => null,
                'file_count' => null, 'expires_at' => now(), 'in_progress' => null])->save();
        });
    }

    private function deleteFile(string $disk, ?string $path): void
    {
        if ($path === null) {
            return;
        }

        try {
            if (Storage::disk($disk)->delete($path)) {
                return;
            }
        } catch (\Throwable $e) {
            Log::warning('youtube.artifact_delete_failed', ['exception' => $e::class]);
        }

        Log::warning('youtube.artifact_delete_deferred', ['disk' => $disk]);
        DeleteWithdrawnArtifact::dispatch($disk, $path)->afterCommit();
    }
}
