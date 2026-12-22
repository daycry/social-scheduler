<?php

namespace App\Services;

use App\Connectors\ConnectorRegistry;
use App\Connectors\Exceptions\ConnectorException;
use App\Connectors\Exceptions\ReconnectRequiredException;
use App\Connectors\Exceptions\ScopeMissingException;
use App\Connectors\Exceptions\TransientPublishException;
use App\Connectors\Google\YouTubeGrantRevoked;
use App\Connectors\Support\StepBudget;
use App\Models\SocialAccount;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Renovacion de credenciales en el momento en que la red las rechaza: un token de acceso caducado no significa que el usuario tenga que
 * reconectar (el de Google dura una hora y basta con que fallen dos pasadas de `RefreshTokens`). Se renueva UNA vez y se repite la
 * llamada; solo si vuelve a rechazarla, o si no se puede renovar, sube el `ReconnectRequiredException` original.
 */
class CredentialRenewal
{
    public function __construct(private readonly ConnectorRegistry $connectors, private readonly SocialAccountService $accounts) {}

    /**
     * Ejecuta `$work` y, si la red rechaza las credenciales, las renueva y lo repite una vez con `true` como argumento. `$account` se
     * actualiza en el sitio, asi que `$work` debe usar ese mismo objeto. Con `$budget` (el del job, que cuenta tambien la renovacion), la
     * repeticion se deja para el siguiente intento si ya no cabe otra llamada.
     *
     * @template T
     *
     * @param  Closure(bool $renewed): T  $work
     * @return T
     */
    public function attempt(SocialAccount $account, Closure $work, ?StepBudget $budget = null): mixed
    {
        try {
            return $work(false);
        } catch (ScopeMissingException $e) {
            throw $e; // falta un permiso: renovar no lo concede
        } catch (ReconnectRequiredException $e) {
            if (! $this->renew($account)) {
                throw $e;
            }
        }
        if ($budget !== null && ! $budget->hasRoom()) {
            throw new TransientPublishException('Las credenciales de la cuenta se han renovado; la publicación sigue en el siguiente intento.', 'sin_tiempo');
        }

        return $work(true);
    }

    /**
     * @return bool `true` si `$account` lleva ahora credenciales distintas de las rechazadas.
     *
     * @throws TransientPublishException No se ha podido saber: ni se renueva ni se da la cuenta por perdida.
     */
    public function renew(SocialAccount $account): bool
    {
        try {
            return self::exclusive($account->id, fn (): bool => $this->renewCurrent($account));
        } catch (YouTubeGrantRevoked $e) {
            $this->accounts->flagReconnection($account, $e->getMessage(), revoked: true);

            return false;
        } catch (ReconnectRequiredException) {
            return false; // quien llama marca la cuenta con el rechazo original
        } catch (ConnectorException|LockTimeoutException $e) {
            Log::warning('social.renewal_transient_error', ['account_id' => $account->id, 'network' => $account->network->value, 'exception' => $e::class]);

            throw new TransientPublishException('No se han podido renovar las credenciales de la cuenta ahora mismo; se reintentará.', 'renovacion_credenciales', $e);
        }
    }

    /**
     * Una sola renovacion a la vez por cuenta: varias redes rotan el token de renovacion y usarlo dos veces lo invalida.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function exclusive(int $accountId, Closure $work): mixed
    {
        return Cache::lock('social:renew:'.$accountId, 60 + (int) config('social.http_timeout', 15))->block(20, $work);
    }

    private function renewCurrent(SocialAccount $account): bool
    {
        $fresh = SocialAccount::withoutUserScope()->find($account->id);
        if ($fresh === null || ! $fresh->isActive()) {
            return false;
        }

        if (hash_equals($account->credentialVersion(), $fresh->credentialVersion())) {
            if (! $this->connectors->has($fresh->network->provider())) {
                return false;
            }
            $result = $this->connectors->forNetwork($fresh->network)->refresh($fresh);
            if ($result->accessToken === $fresh->access_token && ($result->refreshToken ?? $fresh->refresh_token) === $fresh->refresh_token) {
                return false; // la red no emite credenciales nuevas
            }
            $fresh = DB::transaction(function () use ($account, $result): ?SocialAccount {
                $current = SocialAccount::withoutUserScope()->lockForUpdate()->find($account->id);

                // Reconectada o desconectada mientras la red respondia: mandan esas credenciales.
                return $current !== null && $current->isActive() && hash_equals($account->credentialVersion(), $current->credentialVersion())
                    ? $this->accounts->applyRefresh($current, $result)
                    : $current;
            });
            if ($fresh === null || ! $fresh->isActive()) {
                return false;
            }
        }

        $account->setRawAttributes($fresh->getAttributes(), true);

        return true;
    }
}
