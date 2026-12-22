<?php

use App\Connectors\Exceptions\ConnectorException;
use App\Connectors\Exceptions\PermanentPublishException;
use App\Connectors\Exceptions\QuotaExceededException;
use App\Connectors\Exceptions\ReconnectRequiredException;
use App\Connectors\Exceptions\TransientPublishException;
use App\Connectors\Google\Analytics;
use App\Connectors\Google\GoogleConnector;
use App\Connectors\Google\YouTubeClient;
use App\Connectors\Google\YouTubeCompetitors;
use App\Connectors\Google\YouTubeGrantRevoked;
use App\Connectors\LinkedIn\LinkedInClient;
use App\Connectors\Meta\CompetitorNotFound;
use App\Connectors\Meta\GraphClient;
use App\Connectors\Meta\GraphConnectionClient;
use App\Connectors\Meta\MetaConnector;
use App\Connectors\Network;
use App\Connectors\Pinterest\PinterestClient;
use App\Connectors\TikTok\TikTokConnector;
use App\Models\SocialAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

// Tabla de «respuesta de la red -> excepción» de cada cliente: tipo, mensaje para el usuario y código. Se fijó antes de unificar los
// clientes (BE-10, BE-11, BE-13) y es lo que cada red aporta a la base común.

beforeEach(function () {
    Http::preventStrayRequests();
    config(['services.google.client_id' => 'g', 'services.google.client_secret' => 's', 'services.tiktok.client_key' => 'k', 'services.tiktok.client_secret' => 's', 'services.meta.client_id' => 'm', 'services.meta.client_secret' => 's']);
});

/** [clase, mensaje, código] de lo que lanza `$call` con la respuesta indicada (`null` = sin conexión). */
function connectorError(?array $response, Closure $call): array
{
    Http::fake(['*' => $response === null ? fn () => throw new ConnectionException('timeout') : Http::response($response[1], $response[0], $response[2] ?? [])]);
    try {
        $call();
    } catch (ConnectorException|CompetitorNotFound $e) {
        return [$e::class, $e->getMessage(), $e->errorCode ?? null];
    }

    return ['sin error', '', null];
}

test('errores de la API de LinkedIn', function (?array $response, string $class, string $message, ?string $code) {
    expect(connectorError($response, fn () => (new LinkedInClient)->api('GET', 'rest/posts', 'T')))->toBe([$class, $message, $code]);
})->with([
    [null, TransientPublishException::class, 'No se pudo contactar con LinkedIn (tiempo agotado o red).', 'red'],
    [[401, ['message' => 'x']], ReconnectRequiredException::class, 'LinkedIn rechazó las credenciales (x). Reconecta la cuenta.', null],
    [[429, ['message' => 'x'], ['Retry-After' => '60']], QuotaExceededException::class, 'LinkedIn limitó las peticiones de la app (x).', 'rate_limit'],
    [[403, ['error_description' => 'x']], PermanentPublishException::class, 'Faltan permisos en LinkedIn para esta acción (x). Para páginas hace falta la aprobación de Community Management; revisa los permisos y vuelve a conectar.', 'permisos'],
    [[503, 'caido'], TransientPublishException::class, 'LinkedIn no está disponible temporalmente (respuesta inesperada).', 'linkedin_no_disponible'],
    [[408, []], TransientPublishException::class, 'LinkedIn no está disponible temporalmente (respuesta inesperada).', 'linkedin_no_disponible'],
    [[422, ['message' => 'x']], PermanentPublishException::class, 'LinkedIn rechazó la publicación: x', 'rechazada'],
]);

test('errores de la API de Pinterest', function (?array $response, string $class, string $message, ?string $code) {
    expect(connectorError($response, fn () => (new PinterestClient)->api('GET', 'v5/pins', 'T')))->toBe([$class, $message, $code]);
})->with([
    [null, TransientPublishException::class, 'No se pudo contactar con Pinterest (tiempo agotado o red).', 'red'],
    [[401, ['message' => 'x']], ReconnectRequiredException::class, 'Pinterest rechazó las credenciales (x). Reconecta la cuenta.', null],
    [[429, ['message' => 'x']], QuotaExceededException::class, 'Pinterest limitó las peticiones de la app (x).', 'rate_limit'],
    [[403, ['message' => 'x']], PermanentPublishException::class, 'Pinterest negó el permiso (x). Las apps nuevas están en acceso de prueba (solo sandbox) hasta que Pinterest las aprueba; revisa los permisos y vuelve a conectar.', 'permisos'],
    [[500, []], TransientPublishException::class, 'Pinterest no está disponible temporalmente (respuesta inesperada).', 'pinterest_no_disponible'],
    [[408, []], TransientPublishException::class, 'Pinterest no está disponible temporalmente (respuesta inesperada).', 'pinterest_no_disponible'],
    [[400, ['message' => 'x']], PermanentPublishException::class, 'Pinterest rechazó la publicación: x', 'rechazada'],
]);

test('solo Pinterest dice cuándo volver a intentarlo tras un límite de ritmo', function () {
    $this->freezeSecond();
    $retryAt = function (LinkedInClient|PinterestClient $client): ?int {
        try {
            $client->api('GET', 'x', 'T');
        } catch (QuotaExceededException $e) {
            return $e->retryAt !== null ? (int) now()->diffInSeconds($e->retryAt) : null;
        }
    };
    Http::fake(['*' => Http::response([], 429, ['Retry-After' => '60'])]);

    expect($retryAt(new PinterestClient))->toBe(60)->and($retryAt(new LinkedInClient))->toBeNull();
});

test('errores del canje de credenciales', function (string $network, ?array $response, string $class, string $message) {
    $call = [
        'linkedin' => fn () => (new LinkedInClient)->token(['grant_type' => 'refresh_token']),
        'pinterest' => fn () => (new PinterestClient)->token(['grant_type' => 'refresh_token']),
        'google' => fn () => (new GoogleConnector)->refresh(new SocialAccount(['refresh_token' => 'R'])),
        'google-alta' => fn () => (new GoogleConnector)->exchangeCode('c', 'https://app.test/cb'),
        'tiktok' => fn () => (new TikTokConnector)->refresh(new SocialAccount(['refresh_token' => 'R'])),
    ][$network];

    expect(connectorError($response, $call))->toBe([$class, $message, null]);
})->with([
    ['linkedin', null, ConnectorException::class, 'No se pudo contactar con LinkedIn. Se reintentará más tarde.'],
    ['linkedin', [400, ['error' => 'invalid_grant', 'error_description' => 'x']], ReconnectRequiredException::class, 'LinkedIn rechazó las credenciales (x). Reconecta la cuenta.'],
    ['linkedin', [400, ['error' => 'invalid_token']], ReconnectRequiredException::class, 'LinkedIn rechazó las credenciales (invalid_token). Reconecta la cuenta.'],
    ['linkedin', [401, []], ReconnectRequiredException::class, 'LinkedIn rechazó las credenciales (respuesta inesperada). Reconecta la cuenta.'],
    ['linkedin', [503, []], ConnectorException::class, 'LinkedIn no está disponible temporalmente (respuesta inesperada).'],
    ['linkedin', [429, []], ConnectorException::class, 'LinkedIn no está disponible temporalmente (respuesta inesperada).'],
    ['linkedin', [400, ['error' => 'invalid_request']], ConnectorException::class, 'LinkedIn rechazó la conexión: invalid_request'],
    ['linkedin', [200, []], ConnectorException::class, 'LinkedIn rechazó la conexión: respuesta inesperada'],
    ['pinterest', null, ConnectorException::class, 'No se pudo contactar con Pinterest. Se reintentará más tarde.'],
    ['pinterest', [400, ['error' => 'invalid_grant', 'message' => 'x']], ReconnectRequiredException::class, 'Pinterest rechazó las credenciales (x). Reconecta la cuenta.'],
    ['pinterest', [400, ['error' => 'invalid_refresh_token']], ReconnectRequiredException::class, 'Pinterest rechazó las credenciales (invalid_refresh_token). Reconecta la cuenta.'],
    ['pinterest', [401, []], ReconnectRequiredException::class, 'Pinterest rechazó las credenciales (respuesta inesperada). Reconecta la cuenta.'],
    ['pinterest', [429, []], ConnectorException::class, 'Pinterest no está disponible temporalmente (respuesta inesperada).'],
    ['pinterest', [400, ['error_description' => 'x']], ConnectorException::class, 'Pinterest rechazó la conexión: x'],
    ['google', null, ConnectorException::class, 'No se pudo contactar con Google. Se reintentará más tarde.'],
    ['google', [400, ['error' => 'invalid_grant']], YouTubeGrantRevoked::class, 'Google ha rechazado el token de renovación (invalid_grant). Reconecta el canal.'],
    ['google-alta', [400, ['error' => 'invalid_grant']], ReconnectRequiredException::class, 'Google rechazó la renovación (invalid_grant): el acceso fue revocado o caducó. Reconecta el canal.'],
    ['google', [401, ['error' => 'unauthorized_client']], ReconnectRequiredException::class, 'Google rechazó la renovación (unauthorized_client): el acceso fue revocado o caducó. Reconecta el canal.'],
    ['google', [401, ['error' => 'invalid_client']], ConnectorException::class, 'Google devolvió un error al autorizar (invalid_client). Revisa la configuración de credenciales y la URI de redirección.'],
    ['google', [503, []], ConnectorException::class, 'Google no está disponible temporalmente.'],
    ['google', [200, []], ConnectorException::class, 'Google devolvió un error al autorizar. Revisa la configuración de credenciales y la URI de redirección.'],
    ['tiktok', null, ConnectorException::class, 'No se pudo contactar con TikTok. Se reintentará más tarde.'],
    ['tiktok', [400, ['error' => 'access_denied']], ReconnectRequiredException::class, 'TikTok rechazó la renovación (access_denied): el acceso caducó o fue revocado. Reconecta la cuenta.'],
    ['tiktok', [401, ['error' => 'invalid_client']], ConnectorException::class, 'TikTok devolvió un error al autorizar (invalid_client). Revisa las credenciales de la app y la URI de redirección.'],
    ['tiktok', [500, []], ConnectorException::class, 'TikTok no está disponible temporalmente.'],
    ['tiktok', [200, []], ConnectorException::class, 'TikTok devolvió un error al autorizar. Revisa las credenciales de la app y la URI de redirección.'],
]);

test('errores de Meta al conectar', function (?array $response, string $class, string $message) {
    expect(connectorError($response, fn () => (new MetaConnector)->exchangeCode('c', 'https://app.test/cb')))->toBe([$class, $message, null]);
})->with([
    [null, ConnectorException::class, 'No se pudo contactar con Meta. Se reintentará más tarde.'],
    [[400, ['error' => ['code' => 190, 'message' => 'x']]], ReconnectRequiredException::class, 'Meta rechazó las credenciales (x). Reconecta la cuenta.'],
    [[400, ['error' => ['code' => 10, 'message' => 'x']]], ConnectorException::class, 'Permisos insuficientes en Meta: x. Revisa los permisos concedidos y vuelve a conectar.'],
    [[400, ['error' => ['code' => 1, 'message' => '(#200) x']]], ConnectorException::class, 'Permisos insuficientes en Meta: (#200) x. Revisa los permisos concedidos y vuelve a conectar.'],
    [[400, ['error' => ['code' => 341, 'message' => 'x']]], ConnectorException::class, 'Meta no está disponible temporalmente (x).'],
    [[400, ['error' => ['code' => 613, 'message' => 'x']]], ConnectorException::class, 'Meta no está disponible temporalmente (x).'],
    [[500, []], ConnectorException::class, 'Meta no está disponible temporalmente (respuesta inesperada).'],
    [[400, ['error' => ['code' => 100, 'message' => 'x', 'error_user_msg' => 'otro']]], ConnectorException::class, 'Meta devolvió un error: x'],
]);

// YouTube: la misma respuesta de Google se trata distinto según lo que se esté haciendo. Al publicar, un 401 pide reconectar; al leer
// competidores o estadísticas es pasajero, porque marcar la cuenta bloquearía sus subidas programadas.
function youtubeErrorBody(?string $reason, string $message = 'x'): array
{
    return ['error' => ['message' => $message] + ($reason === null ? [] : ['errors' => [['reason' => $reason]]])];
}

test('un error de Meta que no viene como objeto se traduce igual', function (mixed $body) {
    expect(connectorError([400, $body], fn () => (new GraphClient)->post('1/feed', [], 'T')))->toBe([PermanentPublishException::class, 'Meta rechazó la publicación: respuesta inesperada', 'rechazada']);
    expect(connectorError([400, $body], fn () => (new GraphConnectionClient)->get('me', [], 'T')))->toBe([ConnectorException::class, 'Meta devolvió un error: respuesta inesperada', null]);
})->with(['cadena' => [['error' => 'algo']], 'booleano' => [['error' => true]]]);

test('errores de YouTube al publicar', function (int $status, ?string $reason, string $class, string $message, ?string $code) {
    $account = new SocialAccount(['access_token' => 'T']);
    expect(connectorError([$status, youtubeErrorBody($reason)], fn () => (new YouTubeClient)->get($account, 'videos', [])))->toBe([$class, $message, $code]);
})->with([
    [401, 'authError', ReconnectRequiredException::class, 'YouTube rechazó las credenciales (authError). Reconecta el canal.', null],
    [401, null, ReconnectRequiredException::class, 'YouTube rechazó las credenciales (401). Reconecta el canal.', null],
    [403, 'rateLimitExceeded', TransientPublishException::class, 'YouTube limitó temporalmente el ritmo de peticiones; se reintentará.', 'youtube_limite_ritmo'],
    [403, 'quotaExceeded', QuotaExceededException::class, 'YouTube informa de que se agotó el cupo de la API (quotaExceeded).', 'cuota'],
    [400, 'uploadLimitExceeded', QuotaExceededException::class, 'El canal alcanzó su límite diario de subidas de YouTube.', 'cuota'],
    [403, 'forbidden', PermanentPublishException::class, 'YouTube no permite publicar con esta cuenta (forbidden). Revisa los permisos y vuelve a conectar el canal.', 'permisos'],
    [403, null, PermanentPublishException::class, 'YouTube no permite publicar con esta cuenta (x). Revisa los permisos y vuelve a conectar el canal.', 'permisos'],
    [503, 'backendError', TransientPublishException::class, 'YouTube no está disponible temporalmente (backendError).', 'youtube_no_disponible'],
    [429, 'RESOURCE_EXHAUSTED', TransientPublishException::class, 'YouTube no está disponible temporalmente (RESOURCE_EXHAUSTED).', 'youtube_no_disponible'],
    [404, 'playlistNotFound', PermanentPublishException::class, 'YouTube rechazó la publicación: x', 'canal_sin_subidas'],
    [400, 'invalidTitle', PermanentPublishException::class, 'YouTube rechazó la publicación: x', 'rechazada'],
]);

test('errores de YouTube al leer competidores', function (int $status, ?string $reason, string $class, string $message, ?string $code) {
    $account = new SocialAccount(['access_token' => 'T', 'user_id' => 1]);
    expect(connectorError([$status, youtubeErrorBody($reason)], fn () => (new YouTubeCompetitors)->lookup($account, 'canal')))->toBe([$class, $message, $code]);
})->with([
    [401, 'authError', TransientPublishException::class, 'YouTube rechazó el token (puede haber caducado); se reintentará tras renovarlo.', 'youtube_token_caducado'],
    [403, 'quotaExceeded', QuotaExceededException::class, 'YouTube informa de que se agotó el cupo de la API (quotaExceeded).', 'cuota'],
    [429, 'RESOURCE_EXHAUSTED', QuotaExceededException::class, 'YouTube informa de que se agotó el cupo de la API (RESOURCE_EXHAUSTED).', 'cuota'],
    [429, null, QuotaExceededException::class, 'YouTube limitó temporalmente el ritmo de peticiones; se reintentará.', 'youtube_limite_ritmo'],
    [403, 'userRateLimitExceeded', QuotaExceededException::class, 'YouTube limitó temporalmente el ritmo de peticiones; se reintentará.', 'youtube_limite_ritmo'],
    [404, 'channelNotFound', CompetitorNotFound::class, 'No encontramos ese canal de YouTube o no tiene videos públicos.', null],
    [500, null, TransientPublishException::class, 'YouTube no está disponible temporalmente (500).', 'youtube_no_disponible'],
    [403, null, PermanentPublishException::class, 'YouTube no permite consultar canales con esta cuenta (prohibido). Revisa los permisos y vuelve a conectar el canal.', 'permisos'],
    [400, 'invalidFilter', PermanentPublishException::class, 'YouTube rechazó la consulta: x', 'rechazada'],
]);

test('errores de YouTube al leer estadísticas', function (int $status, ?string $reason, string $class, string $message, ?string $code) {
    $account = new SocialAccount(['access_token' => 'T', 'external_id' => 'UC1', 'network' => Network::YouTube]);
    expect(connectorError([$status, youtubeErrorBody($reason)], fn () => (new Analytics)->accountInsights($account, now())))->toBe([$class, $message, $code]);
})->with([
    [401, null, TransientPublishException::class, 'YouTube no está disponible temporalmente (401).', 'youtube_no_disponible'],
    [403, 'quotaExceeded', TransientPublishException::class, 'YouTube no está disponible temporalmente (quotaExceeded).', 'youtube_no_disponible'],
    [429, null, TransientPublishException::class, 'YouTube no está disponible temporalmente (429).', 'youtube_no_disponible'],
    [400, 'backendError', TransientPublishException::class, 'YouTube no está disponible temporalmente (backendError).', 'youtube_no_disponible'],
    [403, 'insufficientPermissions', 'sin error', '', null],
]);

test('errores de YouTube al leer los canales de la cuenta que se conecta', function () {
    $call = function (int $status, array $body): array {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'A', 'refresh_token' => 'R', 'scope' => implode(' ', config('social.google.scopes'))]), '*' => Http::response($body, $status)]);

        try {
            (new GoogleConnector)->exchangeCode('c', 'https://app.test/cb');
        } catch (ConnectorException $e) {
            return [$e::class, $e->getMessage()];
        }

        return [];
    };
    $text = fn (string $reason) => 'YouTube rechazó la consulta del canal ('.$reason.'). Revisa que la API de YouTube Data este habilitada en el proyecto de Google.';

    expect($call(403, youtubeErrorBody('accessNotConfigured')))->toBe([ConnectorException::class, $text('accessNotConfigured')])
        ->and($call(500, []))->toBe([ConnectorException::class, $text('500')]);
});
