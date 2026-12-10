<?php

namespace App\Services;

use App\Analytics\DashboardSnapshotCache;
use App\Connectors\Google\YouTubeResumableUpload;
use App\Connectors\Network;
use App\Enums\PostStatus;
use App\Jobs\DeleteWithdrawnArtifact;
use App\Models\AccountSnapshot;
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
use App\Services\Export\FullExport;
use App\Services\Posts\PostTransitions;
use Closure;
use Illuminate\Database\Eloquent\Builder;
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

            return $write();
        });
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

        $this->purgeCopies($account);
        DashboardSnapshotCache::invalidateAfterCommit($account->brand_id);

        $account->forceFill([
            'name' => 'Canal de YouTube desconectado ('.substr($account->uuid, -8).')', 'username' => null, 'external_id' => self::disconnectedKey($account->brand_id, $account->external_id),
            'access_token' => null, 'refresh_token' => null, 'scopes' => null, 'meta' => null,
            'consent_generation' => (int) $account->consent_generation + 1,
            'token_expires_at' => null, 'refresh_expires_at' => null, 'data_access_expires_at' => null,
        ])->save();
        DB::afterCommit(fn () => Log::notice('youtube.consent_purged', ['account_id' => $account->id, 'trigger' => $trigger]));
    }

    private function purgeTarget(PostTarget $target): void
    {
        DB::afterCommit(fn () => YouTubeResumableUpload::forgetSession($target->id));
        $attributes = [
            'external_id' => null, 'external_reference' => null, 'progress' => null,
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

    private function purgeCopies(SocialAccount $account): void
    {
        // Las reautorizaciones antiguas sobrescribían connected_at en la misma fila.
        $linkedAt = collect([$account->created_at, $account->connected_at])->min();
        $includesChannel = function (Builder $query) use ($account, $linkedAt): void {
            $query->whereJsonContains('source_account_ids', $account->id);
            if ($linkedAt !== null) {
                $query->orWhere(fn ($legacy) => $legacy->whereNull('source_account_ids')->where('created_at', '>=', $linkedAt)
                    ->where(fn ($generated) => $generated->whereNotNull('path')->orWhereIn('status', ['processing', 'ready'])));
            }
        };
        Report::ownedBy($account->user_id)->where('brand_id', $account->brand_id)->where($includesChannel)
            ->lockForUpdate()->eachById(function (Report $report) {
                $path = $report->path;
                DB::afterCommit(fn () => $this->deleteFile(config('filesystems.media'), $path));
                $report->path = null;
                $report->delete();
            });
        // Un ZIP completo contiene todas las marcas del titular.
        DataExport::ownedBy($account->user_id)->where($includesChannel)->lockForUpdate()->eachById(function (DataExport $export) {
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
