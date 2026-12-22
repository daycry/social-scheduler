<?php

namespace App\Connectors\Meta;

use App\Connectors\Exceptions\ConnectorException;
use App\Connectors\Exceptions\ReconnectRequiredException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Graph API para CONECTAR y renovar cuentas de Meta: el mismo transporte que `GraphClient`, con mensajes de conexion en vez de publicacion.
 *
 * Seguridad (CWE-598): ningun token ni secreto viaja en la URL (acaba en logs de proxy/acceso), tampoco el que Graph incrusta en los
 * enlaces `paging.next`.
 */
final class GraphConnectionClient extends GraphClient
{
    /**
     * Intercambios con secretos (`client_secret`, `code`, `fb_exchange_token`): viajan en el CUERPO. Graph admite POST en
     * `oauth/access_token`; si un despliegue necesitara GET, `META_OAUTH_METHOD=get` lo restablece (los secretos volverian a la query:
     * solo como ultimo recurso).
     *
     * @return array<string, mixed>
     */
    public function exchange(#[\SensitiveParameter] array $params): array
    {
        $url = $this->url('oauth/access_token');
        $get = strtolower((string) config('social.meta.oauth_method', 'post')) === 'get';

        return $this->send(fn (PendingRequest $http) => $get ? $http->get($url, $params) : $http->asForm()->post($url, $params));
    }

    /**
     * Recorre una lista de Graph siguiendo `paging.next` (con tope `social.meta.max_pages`) y devuelve los elementos de todas las paginas.
     *
     * @return list<array<string, mixed>>
     */
    public function all(string $path, array $query, #[\SensitiveParameter] string $token): array
    {
        $items = [];
        $max = max(1, (int) config('social.meta.max_pages', 10));
        $page = $this->get($path, $query, $token);

        for ($i = 1; ; $i++) {
            array_push($items, ...($page['data'] ?? []));
            $next = $page['paging']['next'] ?? null;

            if (! is_string($next) || $next === '' || $i >= $max || ! str_starts_with($next, 'https://graph.facebook.com/')) {
                return $items;
            }

            $page = $this->send(fn (PendingRequest $http) => $http->withToken($token)->get(self::withoutToken($next)));
        }
    }

    protected function unreachable(): ConnectorException
    {
        return new ConnectorException('No se pudo contactar con Meta. Se reintentará más tarde.');
    }

    protected function logEvent(): string
    {
        return 'meta.api_error';
    }

    protected function exceptionFor(Response $response, int $code, int $sub, array $error): ConnectorException
    {
        $message = (string) ($error['message'] ?? 'respuesta inesperada');

        return match (true) {
            GraphErrors::needsReconnect($code) => new ReconnectRequiredException('Meta rechazó las credenciales ('.$message.'). Reconecta la cuenta.'),
            GraphErrors::isPermission($code, $message) => new ConnectorException('Permisos insuficientes en Meta: '.$message.'. Revisa los permisos concedidos y vuelve a conectar.'),
            $response->serverError(), GraphErrors::isUnavailable($code), GraphErrors::isRateLimit($code), $code === 341 => new ConnectorException('Meta no está disponible temporalmente ('.$message.').'),
            default => new ConnectorException('Meta devolvió un error: '.$message),
        };
    }

    private static function withoutToken(string $url): string
    {
        [$base, $query] = explode('?', $url, 2) + [1 => ''];
        parse_str($query, $params);
        unset($params['access_token']);

        return $params === [] ? $base : $base.'?'.http_build_query($params);
    }
}
