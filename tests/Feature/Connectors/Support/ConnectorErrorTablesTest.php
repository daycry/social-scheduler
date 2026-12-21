<?php

use App\Connectors\Exceptions\ConnectorException;
use App\Connectors\Exceptions\PermanentPublishException;
use App\Connectors\Exceptions\QuotaExceededException;
use App\Connectors\Exceptions\ReconnectRequiredException;
use App\Connectors\Exceptions\TransientPublishException;
use App\Connectors\Google\GoogleConnector;
use App\Connectors\Google\YouTubeGrantRevoked;
use App\Connectors\LinkedIn\LinkedInClient;
use App\Connectors\Meta\MetaConnector;
use App\Connectors\Pinterest\PinterestClient;
use App\Connectors\TikTok\TikTokConnector;
use App\Models\SocialAccount;
use Illuminate\Http\Client\ConnectionException;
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
    } catch (ConnectorException $e) {
        return [$e::class, $e->getMessage(), $e->errorCode ?? null];
    }

    return ['sin error', '', null];
}

test('errores de la API de LinkedIn', function (?array $response, string $class, string $message, ?string $code) {
    expect(connectorError($response, fn () => (new LinkedInClient)->api('GET', 'rest/posts', 'T')))->toBe([$class, $message, $code]);
})->with([
    [null, TransientPublishException::class, 'No se pudo contactar con LinkedIn (tiempo agotado o red).', 'red'],
    [[401, ['message' => 'x']], ReconnectRequiredException::class, 'LinkedIn rechazo las credenciales (x). Reconecta la cuenta.', null],
    [[429, ['message' => 'x'], ['Retry-After' => '60']], QuotaExceededException::class, 'LinkedIn limito las peticiones de la app (x).', 'rate_limit'],
    [[403, ['error_description' => 'x']], PermanentPublishException::class, 'Faltan permisos en LinkedIn para esta accion (x). Para paginas hace falta la aprobacion de Community Management; revisa los permisos y vuelve a conectar.', 'permisos'],
    [[503, 'caido'], TransientPublishException::class, 'LinkedIn no esta disponible temporalmente (respuesta inesperada).', 'linkedin_no_disponible'],
    [[408, []], TransientPublishException::class, 'LinkedIn no esta disponible temporalmente (respuesta inesperada).', 'linkedin_no_disponible'],
    [[422, ['message' => 'x']], PermanentPublishException::class, 'LinkedIn rechazo la publicacion: x', 'rechazada'],
]);

test('errores de la API de Pinterest', function (?array $response, string $class, string $message, ?string $code) {
    expect(connectorError($response, fn () => (new PinterestClient)->api('GET', 'v5/pins', 'T')))->toBe([$class, $message, $code]);
})->with([
    [null, TransientPublishException::class, 'No se pudo contactar con Pinterest (tiempo agotado o red).', 'red'],
    [[401, ['message' => 'x']], ReconnectRequiredException::class, 'Pinterest rechazo las credenciales (x). Reconecta la cuenta.', null],
    [[429, ['message' => 'x']], QuotaExceededException::class, 'Pinterest limito las peticiones de la app (x).', 'rate_limit'],
    [[403, ['message' => 'x']], PermanentPublishException::class, 'Pinterest nego el permiso (x). Las apps nuevas estan en acceso de prueba (solo sandbox) hasta que Pinterest las aprueba; revisa los permisos y vuelve a conectar.', 'permisos'],
    [[500, []], TransientPublishException::class, 'Pinterest no esta disponible temporalmente (respuesta inesperada).', 'pinterest_no_disponible'],
    [[408, []], TransientPublishException::class, 'Pinterest no esta disponible temporalmente (respuesta inesperada).', 'pinterest_no_disponible'],
    [[400, ['message' => 'x']], PermanentPublishException::class, 'Pinterest rechazo la publicacion: x', 'rechazada'],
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
    ['linkedin', null, ConnectorException::class, 'No se pudo contactar con LinkedIn. Se reintentara mas tarde.'],
    ['linkedin', [400, ['error' => 'invalid_grant', 'error_description' => 'x']], ReconnectRequiredException::class, 'LinkedIn rechazo las credenciales (x). Reconecta la cuenta.'],
    ['linkedin', [400, ['error' => 'invalid_token']], ReconnectRequiredException::class, 'LinkedIn rechazo las credenciales (invalid_token). Reconecta la cuenta.'],
    ['linkedin', [401, []], ReconnectRequiredException::class, 'LinkedIn rechazo las credenciales (respuesta inesperada). Reconecta la cuenta.'],
    ['linkedin', [503, []], ConnectorException::class, 'LinkedIn no esta disponible temporalmente (respuesta inesperada).'],
    ['linkedin', [429, []], ConnectorException::class, 'LinkedIn no esta disponible temporalmente (respuesta inesperada).'],
    ['linkedin', [400, ['error' => 'invalid_request']], ConnectorException::class, 'LinkedIn rechazo la conexion: invalid_request'],
    ['linkedin', [200, []], ConnectorException::class, 'LinkedIn rechazo la conexion: respuesta inesperada'],
    ['pinterest', null, ConnectorException::class, 'No se pudo contactar con Pinterest. Se reintentara mas tarde.'],
    ['pinterest', [400, ['error' => 'invalid_grant', 'message' => 'x']], ReconnectRequiredException::class, 'Pinterest rechazo las credenciales (x). Reconecta la cuenta.'],
    ['pinterest', [400, ['error' => 'invalid_refresh_token']], ReconnectRequiredException::class, 'Pinterest rechazo las credenciales (invalid_refresh_token). Reconecta la cuenta.'],
    ['pinterest', [401, []], ReconnectRequiredException::class, 'Pinterest rechazo las credenciales (respuesta inesperada). Reconecta la cuenta.'],
    ['pinterest', [429, []], ConnectorException::class, 'Pinterest no esta disponible temporalmente (respuesta inesperada).'],
    ['pinterest', [400, ['error_description' => 'x']], ConnectorException::class, 'Pinterest rechazo la conexion: x'],
    ['google', null, ConnectorException::class, 'No se pudo contactar con Google. Se reintentara mas tarde.'],
    ['google', [400, ['error' => 'invalid_grant']], YouTubeGrantRevoked::class, 'Google ha rechazado el token de renovación (invalid_grant). Reconecta el canal.'],
    ['google-alta', [400, ['error' => 'invalid_grant']], ReconnectRequiredException::class, 'Google rechazo la renovacion (invalid_grant): el acceso fue revocado o caduco. Reconecta el canal.'],
    ['google', [401, ['error' => 'unauthorized_client']], ReconnectRequiredException::class, 'Google rechazo la renovacion (unauthorized_client): el acceso fue revocado o caduco. Reconecta el canal.'],
    ['google', [401, ['error' => 'invalid_client']], ConnectorException::class, 'Google devolvio un error al autorizar (invalid_client). Revisa la configuracion de credenciales y la URI de redireccion.'],
    ['google', [503, []], ConnectorException::class, 'Google no esta disponible temporalmente.'],
    ['google', [200, []], ConnectorException::class, 'Google devolvio un error al autorizar. Revisa la configuracion de credenciales y la URI de redireccion.'],
    ['tiktok', null, ConnectorException::class, 'No se pudo contactar con TikTok. Se reintentara mas tarde.'],
    ['tiktok', [400, ['error' => 'access_denied']], ReconnectRequiredException::class, 'TikTok rechazo la renovacion (access_denied): el acceso caduco o fue revocado. Reconecta la cuenta.'],
    ['tiktok', [401, ['error' => 'invalid_client']], ConnectorException::class, 'TikTok devolvio un error al autorizar (invalid_client). Revisa las credenciales de la app y la URI de redireccion.'],
    ['tiktok', [500, []], ConnectorException::class, 'TikTok no esta disponible temporalmente.'],
    ['tiktok', [200, []], ConnectorException::class, 'TikTok devolvio un error al autorizar. Revisa las credenciales de la app y la URI de redireccion.'],
]);

test('errores de Meta al conectar', function (?array $response, string $class, string $message) {
    expect(connectorError($response, fn () => (new MetaConnector)->exchangeCode('c', 'https://app.test/cb')))->toBe([$class, $message, null]);
})->with([
    [null, ConnectorException::class, 'No se pudo contactar con Meta. Se reintentara mas tarde.'],
    [[400, ['error' => ['code' => 190, 'message' => 'x']]], ReconnectRequiredException::class, 'Meta rechazo las credenciales (x). Reconecta la cuenta.'],
    [[400, ['error' => ['code' => 10, 'message' => 'x']]], ConnectorException::class, 'Permisos insuficientes en Meta: x. Revisa los permisos concedidos y vuelve a conectar.'],
    [[400, ['error' => ['code' => 1, 'message' => '(#200) x']]], ConnectorException::class, 'Permisos insuficientes en Meta: (#200) x. Revisa los permisos concedidos y vuelve a conectar.'],
    [[400, ['error' => ['code' => 341, 'message' => 'x']]], ConnectorException::class, 'Meta no esta disponible temporalmente (x).'],
    [[400, ['error' => ['code' => 613, 'message' => 'x']]], ConnectorException::class, 'Meta no esta disponible temporalmente (x).'],
    [[500, []], ConnectorException::class, 'Meta no esta disponible temporalmente (respuesta inesperada).'],
    [[400, ['error' => ['code' => 100, 'message' => 'x', 'error_user_msg' => 'otro']]], ConnectorException::class, 'Meta devolvio un error: x'],
]);
