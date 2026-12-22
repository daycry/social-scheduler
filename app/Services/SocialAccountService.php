<?php

namespace App\Services;

use App\Connectors\ConnectorRegistry;
use App\Connectors\Contracts\RevokesAccessToken;
use App\Connectors\Data\ConnectionCandidate;
use App\Connectors\Data\RefreshResult;
use App\Connectors\Network;
use App\Jobs\BackfillMetrics;
use App\Models\Brand;
use App\Models\SocialAccount;
use App\Models\User;
use App\Notifications\ReconnectRequired;
use App\Support\Ownership;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Capa unica para web, jobs y MCP. Exige siempre el usuario/marca explicito:
 * ninguna ruta de entrada consulta cuentas sin identidad ni cruza usuarios.
 */
class SocialAccountService
{
    /**
     * Cuentas visibles de la marca. Las `desconectada` no se listan (CA-03: desconectar la quita de la
     * lista); la fila se conserva solo como historico y `connect()` la reactiva si se vuelve a conectar.
     *
     * @return Collection<int, SocialAccount>
     */
    public function listForBrand(User $user, Brand $brand): Collection
    {
        $this->assertOwns($user, $brand);

        return SocialAccount::ownedBy($user->id)
            ->where('brand_id', $brand->id)
            ->where('status', '!=', SocialAccount::STATUS_DISCONNECTED)
            ->orderBy('network')->orderBy('name')
            ->get();
    }

    public function find(User $user, int|string $id): ?SocialAccount
    {
        return SocialAccount::ownedBy($user->id)->find($id);
    }

    /** Crea o actualiza (por marca+red+id externo) y deja la cuenta `activa`. */
    public function connect(User $user, Brand $brand, ConnectionCandidate $candidate): SocialAccount
    {
        $this->assertOwns($user, $brand);

        $account = $this->withConnectionLock($user->id, $candidate->network, $candidate->externalId,
            fn () => DB::transaction(fn () => $this->storeConnection($user, $brand, $candidate)));

        // Historico inicial de metricas (T-36): job en cola `metrics`; un fallo al encolar nunca rompe la conexion.
        if (config('social.analytics.backfill_on_connect', true)) {
            try {
                BackfillMetrics::dispatch($account->id);
            } catch (Throwable $e) {
                report($e);
                Log::warning('analytics.backfill_dispatch_failed', ['account_id' => $account->id, 'exception' => $e::class]);
            }
        }

        return $account;
    }

    private function storeConnection(User $user, Brand $brand, ConnectionCandidate $candidate): SocialAccount
    {
        $keys = [$candidate->externalId];
        if ($candidate->network === Network::YouTube) {
            $keys[] = YouTubeDataService::disconnectedKey($brand->id, $candidate->externalId);
        }

        $account = SocialAccount::ownedBy($user->id)->where('brand_id', $brand->id)->where('network', $candidate->network)
            ->whereIn('external_id', $keys)->lockForUpdate()->first() ?? new SocialAccount(['network' => $candidate->network]);
        if ($account->exists && $account->status === SocialAccount::STATUS_DISCONNECTED) {
            app(YouTubeDataService::class)->purge($account, 'legacy_disconnected');
        }

        $continuousGrant = $candidate->network === Network::YouTube && $account->external_id === $candidate->externalId
            && $account->status !== SocialAccount::STATUS_DISCONNECTED;
        $account->user_id = $user->id;
        $account->brand_id = $brand->id;
        $account->fill([
            'external_id' => $candidate->externalId,
            'name' => $candidate->name,
            'username' => $candidate->username,
            'status' => SocialAccount::STATUS_ACTIVE,
            'access_token' => $candidate->accessToken,
            'refresh_token' => $candidate->refreshToken,
            'credential_secret' => $candidate->secret,
            'token_expires_at' => $candidate->tokenExpiresAt,
            'refresh_expires_at' => $candidate->refreshExpiresAt,
            'data_access_expires_at' => $candidate->dataAccessExpiresAt,
            'refresh_failures' => 0,
            'scopes' => $candidate->scopes,
            // Conserva opciones por cuenta ya guardadas (p. ej. tiktok.direct_post) al reconectar.
            'meta' => array_merge($account->meta ?? [], $candidate->meta),
            'last_error' => null,
            'connected_at' => $continuousGrant ? ($account->connected_at ?? now()) : now(),
            'last_refreshed_at' => now(),
        ]);
        if ($candidate->network === Network::YouTube) {
            $account->youtube_verified_at = now();
        }
        $account->save();
        if ($candidate->network === Network::YouTube && ! $continuousGrant) {
            ArtifactAccountSources::includeInProcessingExport($account);
        }

        return $account;
    }

    /** Conserva el destino interno de las publicaciones al retirar las credenciales. */
    public function disconnect(SocialAccount $account): SocialAccount
    {
        $this->withConnectionLock($account->user_id, $account->network, $account->external_id, fn () => $this->disconnectCurrent($account));

        return $account->refresh();
    }

    private function withConnectionLock(int $userId, Network $network, string $externalId, \Closure $work, bool $wait = true): mixed
    {
        $key = 'social:consent:'.$userId.':'.$network->value.':'.hash('sha256', $externalId);

        $lock = Cache::lock($key, 60 + (int) config('social.http_timeout', 15));

        return $wait ? $lock->block(20, $work) : $lock->get($work);
    }

    /** @return array<string,list<string>> Nombres de otras marcas propias por canal. */
    public function sharedChannelBrands(int $userId, int $brandId, array $channels): array
    {
        if ($channels === []) {
            return [];
        }

        return SocialAccount::ownedBy($userId)->where('social_accounts.brand_id', '!=', $brandId)
            ->where('network', Network::YouTube)->whereIn('external_id', $channels)
            ->where('status', '!=', SocialAccount::STATUS_DISCONNECTED)
            ->join('brands', 'brands.id', '=', 'social_accounts.brand_id')->where('brands.user_id', $userId)
            ->orderBy('brands.name')->get(['social_accounts.external_id', 'brands.name as brand_name'])
            ->groupBy('external_id')->map(fn ($rows) => $rows->pluck('brand_name')->all())->all();
    }

    private function disconnectCurrent(SocialAccount $account): void
    {
        $observed = SocialAccount::ownedBy($account->user_id)->findOrFail($account->id);
        if ($observed->status !== SocialAccount::STATUS_DISCONNECTED) {
            if ($observed->network === Network::YouTube && $this->sharedChannelBrands($observed->user_id, $observed->brand_id, [$observed->external_id]) !== []) {
                Log::notice('youtube.shared_channel_retained', ['account_id' => $observed->id]);
            } elseif ($observed->network !== Network::YouTube || ! str_starts_with($observed->external_id, 'revoked:')) {
                $this->revokeAccess($observed);
            }
        }

        DB::transaction(function () use ($observed) {
            $current = SocialAccount::ownedBy($observed->user_id)->lockForUpdate()->findOrFail($observed->id);
            app(YouTubeDataService::class)->purge($current, 'disconnect');
            $current->user->notifications()->where('type', ReconnectRequired::class)
                ->where('data->social_account_id', $current->uuid)->delete();

            $current->forceFill([
                'status' => SocialAccount::STATUS_DISCONNECTED,
                'access_token' => null,
                'refresh_token' => null,
                'credential_secret' => null,
                'token_expires_at' => null,
                'refresh_expires_at' => null,
                'data_access_expires_at' => null,
                'refresh_failures' => 0,
                'last_error' => null,
            ])->save();
        });
    }

    private function revokeAccess(SocialAccount $account): void
    {
        $context = ['account_id' => $account->id, 'network' => $account->network->value];

        try {
            // El registro construye el conector de Bluesky, que depende de este servicio.
            $connectors = app(ConnectorRegistry::class);
            if (! $connectors->has($account->network->provider())) {
                return;
            }

            $connector = $connectors->forNetwork($account->network);
            if (! $connector instanceof RevokesAccessToken) {
                return;
            }

            $token = ($account->network === Network::YouTube ? $account->refresh_token : null) ?: $account->access_token;
            if ($token === null || $token === '') {
                Log::warning('connections.revoke_failed', $context + ['reason' => 'missing_access_token']);

                return;
            }

            $connector->revokeAccessToken($token);
        } catch (Throwable $e) {
            Log::warning('connections.revoke_failed', $context + ['exception' => $e::class, 'code' => (int) $e->getCode()]);
        }
    }

    public function applyRefresh(SocialAccount $account, RefreshResult $result): SocialAccount
    {
        $account->forceFill([
            'access_token' => $result->accessToken,
            'refresh_token' => $result->refreshToken ?? $account->refresh_token,
            'token_expires_at' => $result->tokenExpiresAt,
            'refresh_expires_at' => $result->refreshExpiresAt ?? $account->refresh_expires_at,
            'data_access_expires_at' => $result->dataAccessExpiresAt ?? $account->data_access_expires_at,
            'status' => SocialAccount::STATUS_ACTIVE,
            'refresh_failures' => 0,
            'last_error' => null,
            'last_refreshed_at' => now(),
        ])->save();

        return $account;
    }

    /** Anota un fallo transitorio de renovacion y devuelve cuantos van seguidos. */
    public function recordTransientFailure(SocialAccount $account, string $reason): int
    {
        $account->forceFill([
            'refresh_failures' => (int) $account->refresh_failures + 1,
            'last_error' => mb_substr($reason, 0, 500),
        ])->save();

        return (int) $account->refresh_failures;
    }

    /** @return bool true si la cuenta acaba de pasar a `requiere_reconexion` (para notificar una sola vez). */
    public function markRequiresReconnection(SocialAccount $account, string $reason): bool
    {
        $changed = $account->status !== SocialAccount::STATUS_RECONNECT;

        $account->forceFill([
            'status' => SocialAccount::STATUS_RECONNECT,
            'last_error' => mb_substr($reason, 0, 500),
        ])->save();

        return $changed;
    }

    /**
     * La retirada o renovación explícita tiene preferencia sobre un rechazo de las credenciales anteriores.
     * El refresco, la publicación y el sondeo comparten la transición y el envío del aviso.
     */
    public function flagReconnection(SocialAccount $account, string $reason, bool $revoked = false): void
    {
        $this->withConnectionLock($account->user_id, $account->network, $account->external_id, function () use ($account, $reason, $revoked) {
            $changed = DB::transaction(function () use ($account, $reason, $revoked) {
                $fresh = SocialAccount::ownedBy($account->user_id)->lockForUpdate()->find($account->id);
                if (! $fresh || ! hash_equals($account->credentialVersion(), $fresh->credentialVersion())
                    || (! $fresh->isActive() && ! ($revoked && $fresh->needsReconnection()))) {
                    return null;
                }
                if ($revoked) {
                    app(YouTubeDataService::class)->purge($fresh, 'invalid_grant');
                }

                return $this->markRequiresReconnection($fresh, $reason) ? $fresh : null;
            });
            if ($changed !== null) {
                try {
                    $changed->user->notify(new ReconnectRequired($changed, $reason));
                } catch (Throwable $e) {
                    report($e);
                    Log::error('social.reconnect_notification_failed', ['account_id' => $changed->id, 'exception' => $e::class]);
                }
            }
        }, wait: false);
    }

    private function assertOwns(User $user, Brand $brand): void
    {
        if (! Ownership::matches($brand, $user)) {
            throw new InvalidArgumentException('La marca no pertenece al usuario.');
        }
    }
}
