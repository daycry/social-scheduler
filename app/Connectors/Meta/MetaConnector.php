<?php

namespace App\Connectors\Meta;

use App\Connectors\Contracts\OAuthConnector;
use App\Connectors\Data\ConnectionCandidate;
use App\Connectors\Data\RefreshResult;
use App\Connectors\Exceptions\ConnectorException;
use App\Connectors\Exceptions\ReconnectRequiredException;
use App\Connectors\Network;
use App\Models\SocialAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Conector de Meta (Facebook Paginas + Instagram profesional) contra Graph API con version fija.
 *
 * Hallazgos del spike (spike-report.md) que respeta:
 *  - `/dialog/oauth` con `scope` (cada permiso activado en su caso de uso de la app).
 *  - Token largo via `fb_exchange_token`.
 *  - Las Paginas de portfolios empresariales no salen en `me/accounts`: se leen tambien
 *    `me/businesses` -> `owned_pages` / `client_pages` (requiere business_management).
 *  - IG solo si la Pagina tiene `instagram_business_account`.
 *  - `data_access_expires_at` (90 dias) -> al caducar hay que reconectar.
 */
class MetaConnector implements OAuthConnector
{
    private const PAGE_FIELDS = 'id,name,access_token,instagram_business_account{id,username}';

    /** Sin estos permisos no se puede publicar: se rechaza la conexion con un mensaje legible. */
    private const CRITICAL_SCOPES = ['pages_show_list', 'pages_manage_posts'];

    /** Permiso necesario para PUBLICAR en Instagram (conectar para leer funciona sin el). */
    private const IG_PUBLISH_SCOPES = ['instagram_content_publish'];

    public function __construct(private readonly GraphConnectionClient $graph = new GraphConnectionClient) {}

    public function provider(): string
    {
        return 'meta';
    }

    public function networks(): array
    {
        return [Network::Facebook, Network::Instagram];
    }

    public function refreshMarginHours(): int
    {
        return (int) config('social.refresh_margin_hours.meta', 168);
    }

    public function authorizationUrl(string $state, string $redirectUri, bool $rerequest = false): string
    {
        $query = [
            'client_id' => config('services.meta.client_id'),
            'redirect_uri' => $redirectUri,
            'scope' => implode(',', config('social.meta.scopes')),
            'response_type' => 'code',
            'state' => $state,
        ];

        // Fuerza a Meta a volver a mostrar la seleccion de Paginas/cuentas IG.
        if ($rerequest) {
            $query['auth_type'] = 'rerequest';
        }

        return 'https://www.facebook.com/'.$this->version().'/dialog/oauth?'.http_build_query($query);
    }

    public function exchangeCode(string $code, string $redirectUri): array
    {
        $short = $this->graph->exchange([
            'client_id' => config('services.meta.client_id'),
            'client_secret' => config('services.meta.client_secret'),
            'redirect_uri' => $redirectUri,
            'code' => $code,
        ]);

        if (empty($short['access_token'])) {
            throw new ConnectorException('Meta no devolvió un token de acceso. Vuelve a intentar la conexión.');
        }

        $long = $this->exchangeForLongLived($short['access_token']);
        $userToken = $long['access_token'];
        $expiresAt = isset($long['expires_in']) ? CarbonImmutable::now()->addSeconds((int) $long['expires_in']) : null;

        // Estricto: si debug_token falla no se puede saber que permisos se concedieron, y saltarse la
        // comprobacion dejaria conectar paginas sin poder publicar. Se pide reintentar.
        $debug = $this->debugToken($userToken, strict: true);
        $granted = $debug['scopes'] ?? [];
        $missing = array_values(array_diff(self::CRITICAL_SCOPES, $granted));

        if ($missing !== []) {
            throw new ConnectorException('Faltan permisos obligatorios de Meta: '.implode(', ', $missing).'. Vuelve a conectar y acepta todos los permisos.');
        }

        $dataAccess = $this->timestamp($debug['data_access_expires_at'] ?? null);
        $scopes = $granted;
        // Sin este permiso Instagram se puede conectar para leer, pero no ofrecer publicar (aviso en la UI).
        $igMissing = array_values(array_diff(self::IG_PUBLISH_SCOPES, $granted));

        $candidates = [];
        foreach ($this->fetchPages($userToken) as $page) {
            $meta = ['page_id' => $page['id'], 'page_name' => $page['name'] ?? null, 'business' => $page['business'] ?? null];
            $pageToken = $page['access_token'] ?? null;

            if (! $pageToken) {
                continue;
            }

            $candidates[] = new ConnectionCandidate(
                network: Network::Facebook,
                externalId: (string) $page['id'],
                name: $page['name'] ?? 'Página '.$page['id'],
                username: null,
                accessToken: $pageToken,
                refreshToken: $userToken,
                tokenExpiresAt: $expiresAt,
                dataAccessExpiresAt: $dataAccess,
                scopes: $scopes,
                meta: $meta,
            );

            if (! empty($page['instagram_business_account']['id'])) {
                $ig = $page['instagram_business_account'];
                $candidates[] = new ConnectionCandidate(
                    network: Network::Instagram,
                    externalId: (string) $ig['id'],
                    name: $ig['username'] ?? 'Instagram '.$ig['id'],
                    username: $ig['username'] ?? null,
                    accessToken: $pageToken,
                    refreshToken: $userToken,
                    tokenExpiresAt: $expiresAt,
                    dataAccessExpiresAt: $dataAccess,
                    scopes: $scopes,
                    meta: array_merge($meta, ['missing_scopes' => $igMissing]),
                );
            }
        }

        if ($candidates === []) {
            throw new ConnectorException('No se encontró ninguna Página de Facebook que administres. Revisa que tu usuario tenga rol en la Página y que hayas marcado la Página durante la autorización.');
        }

        return $candidates;
    }

    public function refresh(SocialAccount $account): RefreshResult
    {
        $userToken = $account->refresh_token;

        if (! $userToken) {
            throw new ReconnectRequiredException('La cuenta no tiene token de renovación: reconecta Meta.');
        }

        if ($account->data_access_expires_at && $account->data_access_expires_at->isPast()) {
            throw new ReconnectRequiredException('El acceso a datos de Meta (90 días) ha caducado: vuelve a iniciar sesión para renovarlo.');
        }

        // FB e IG de la misma Pagina (y todas las Paginas del mismo login) comparten token de usuario: el
        // canje se hace una vez por token y los demas jobs reutilizan el resultado (cifrado, 10 min).
        [$long, $debug] = $this->renewUserToken($userToken);
        $newUserToken = $long['access_token'];

        if (($debug['is_valid'] ?? true) === false) {
            throw new ReconnectRequiredException('Meta ha invalidado el acceso (cambio de contraseña, permisos retirados o app eliminada): reconecta la cuenta.');
        }

        $pageId = $account->meta['page_id'] ?? $account->external_id;
        $pageToken = $account->access_token;

        try {
            $page = $this->graph->get($pageId, ['fields' => 'access_token'], $newUserToken);
            $pageToken = $page['access_token'] ?? $pageToken;
        } catch (ReconnectRequiredException $e) {
            throw $e; // 190 / acceso revocado a la Pagina: no se da por renovada con el token viejo
        } catch (ConnectorException $e) {
            // Fallo transitorio: el token de Pagina anterior sigue siendo valido mientras no se revoque.
            Log::notice('meta.page_token_refetch_failed', ['account_id' => $account->id]);
        }

        return new RefreshResult(
            accessToken: $pageToken ?? '',
            refreshToken: $newUserToken,
            tokenExpiresAt: isset($long['expires_in']) ? CarbonImmutable::now()->addSeconds((int) $long['expires_in']) : $account->token_expires_at,
            dataAccessExpiresAt: $this->timestamp($debug['data_access_expires_at'] ?? null),
        );
    }

    /** @return array{0: array{access_token: string, expires_in?: int}, 1: array<string, mixed>} */
    private function renewUserToken(string $userToken): array
    {
        $key = 'meta.renew.'.hash('sha256', $userToken);

        try {
            $cached = Cache::get($key);
            $payload = $cached ? json_decode(Crypt::decryptString($cached), true) : null;
        } catch (\Throwable) {
            $payload = null;
        }

        if (is_array($payload) && isset($payload['long']['access_token'])) {
            return [$payload['long'], $payload['debug'] ?? []];
        }

        $long = $this->exchangeForLongLived($userToken);
        $debug = $this->debugToken($long['access_token']);

        Cache::put($key, Crypt::encryptString(json_encode(['long' => $long, 'debug' => $debug])), 600);

        return [$long, $debug];
    }

    /** @return array{access_token: string, expires_in?: int} */
    private function exchangeForLongLived(string $token): array
    {
        $long = $this->graph->exchange([
            'grant_type' => 'fb_exchange_token',
            'client_id' => config('services.meta.client_id'),
            'client_secret' => config('services.meta.client_secret'),
            'fb_exchange_token' => $token,
        ]);

        if (empty($long['access_token'])) {
            throw new ConnectorException('Meta no devolvió un token de larga duración.');
        }

        return $long;
    }

    /** @return array<string, mixed> */
    private function debugToken(string $token, bool $strict = false): array
    {
        try {
            // `debug_token` solo admite GET (un POST devuelve 100/33 «Unsupported post request», comprobado 2026-10-21): el
            // token de APP (`client_id|client_secret`) va en `Authorization: Bearer` y el inspeccionado (`input_token`) en la
            // query, que Graph exige ahi. Es una llamada servidor a servidor por TLS; el secreto de la app nunca va en la URL.
            $data = $this->graph->get('debug_token', ['input_token' => $token], config('services.meta.client_id').'|'.config('services.meta.client_secret'));
        } catch (ConnectorException $e) {
            if ($e instanceof ReconnectRequiredException) {
                throw $e;
            }

            Log::notice('meta.debug_token_failed');

            if ($strict) {
                throw new ConnectorException('No se pudieron comprobar los permisos concedidos en Meta. Vuelve a intentar la conexión en unos minutos.');
            }

            // En el refresco no es critico: se conserva lo que ya hay y se reintenta en la siguiente pasada.
            return [];
        }

        $info = $data['data'] ?? [];

        if ($strict && $info === []) {
            throw new ConnectorException('Meta no devolvió información sobre los permisos concedidos. Vuelve a intentar la conexión.');
        }

        return $info;
    }

    /** @return list<array<string, mixed>> */
    private function fetchPages(string $userToken): array
    {
        $pages = [];

        foreach ($this->graph->all('me/accounts', ['fields' => self::PAGE_FIELDS, 'limit' => 100], $userToken) as $page) {
            $pages[$page['id']] = $page;
        }

        // Paginas de portfolios empresariales (no salen en me/accounts).
        try {
            $businesses = $this->graph->all('me/businesses', ['fields' => 'id,name', 'limit' => 100], $userToken);
        } catch (ConnectorException) {
            $businesses = [];
        }

        foreach ($businesses as $business) {
            foreach (['owned_pages', 'client_pages'] as $edge) {
                try {
                    $edgePages = $this->graph->all($business['id'].'/'.$edge, ['fields' => self::PAGE_FIELDS, 'limit' => 100], $userToken);
                } catch (ConnectorException) {
                    continue;
                }

                foreach ($edgePages as $page) {
                    $page['business'] = $business['name'] ?? null;
                    $pages[$page['id']] ??= $page;
                }
            }
        }

        return array_values($pages);
    }

    private function version(): string
    {
        return config('social.meta.graph_version', 'v23.0');
    }

    private function timestamp(mixed $value): ?CarbonImmutable
    {
        return is_numeric($value) && (int) $value > 0 ? CarbonImmutable::createFromTimestampUTC((int) $value) : null;
    }
}
