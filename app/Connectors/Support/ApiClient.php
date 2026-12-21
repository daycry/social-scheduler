<?php

namespace App\Connectors\Support;

use App\Connectors\Exceptions\ConnectorException;
use App\Connectors\Exceptions\PermanentPublishException;
use App\Connectors\Exceptions\QuotaExceededException;
use App\Connectors\Exceptions\ReconnectRequiredException;
use App\Connectors\Exceptions\TransientPublishException;
use App\Connectors\Network;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Base de los clientes HTTP de las redes con API REST y errores por estado (LinkedIn y Pinterest). El token viaja siempre en
 * `Authorization: Bearer`, nunca en la URL ni en los registros. Traduce los errores a las excepciones de la cola: 401 -> reconectar;
 * 429 -> cuota; 5xx, 408 y red -> transitorio; 403 y los demas 4xx -> permanente con mensaje legible. Cada red aporta su direccion, sus
 * cabeceras, los dominios a los que puede mandar una subida y lo que cambia en sus errores.
 */
abstract class ApiClient
{
    abstract protected function network(): Network;

    abstract protected function baseUrl(): string;

    /** @return list<string> dominios a los que la red puede mandar una subida (URL devuelta por su API); se rechaza cualquier otro */
    abstract protected function uploadDomains(): array;

    /** Texto del 403: cada red explica que permiso o aprobacion falta. */
    abstract protected function forbiddenMessage(string $detail): string;

    /** @param array<string, mixed> $json */
    abstract protected function errorDetail(array $json): mixed;

    /** @param array<string, mixed> $json */
    abstract protected function errorCode(array $json): mixed;

    /** @return array<string, string> */
    protected function headers(): array
    {
        return [];
    }

    /** Cuando se puede volver a intentar tras un 429, si la red lo dice. */
    protected function retryAt(Response $response): ?CarbonInterface
    {
        return null;
    }

    /** GET/POST de la API REST con el token del usuario. `$read` marca lecturas opcionales (un rechazo es esperable). */
    public function api(string $method, string $path, #[\SensitiveParameter] string $token, ?array $json = null, array $query = [], array $headers = [], bool $read = false): Response
    {
        $http = Http::timeout((int) config('social.http_timeout', 15))->acceptJson()->withToken($token)->withHeaders($this->headers())->withHeaders($headers);
        $url = $this->baseUrl().'/'.ltrim($path, '/');

        return $this->accepted($this->send(fn () => match (strtoupper($method)) {
            'GET' => $http->get($url, $query),
            'POST' => $http->withQueryParameters($query)->post($url, $json ?? new \stdClass),
            default => throw new \InvalidArgumentException("Metodo $method no soportado."),
        }, 'No se pudo contactar con '.$this->network()->label().' (tiempo agotado o red).'), $read);
    }

    /**
     * Envia una subida a la direccion que dio la red, comprobada antes. No interpreta el resultado: cada red decide que respuestas acepta.
     *
     * @param  Closure(PendingRequest): Response  $call
     */
    protected function sendUpload(string $url, float $timeout, string $what, Closure $call): Response
    {
        $label = $this->network()->label();
        TrustedUrl::assertUpload($url, $this->uploadDomains(), $label.' devolvio una URL de subida no reconocida; no se envia '.$what.'.');

        return $this->send(fn () => $call(Http::timeout($timeout)), 'No se pudo subir '.$what.' a '.$label.' (tiempo agotado o red).');
    }

    protected function accepted(Response $response, bool $read = false): Response
    {
        return $response->successful() ? $response : throw $this->exceptionFor($response, $read);
    }

    /** @param  Closure(): Response  $call */
    private function send(Closure $call, string $unreachable): Response
    {
        try {
            return $call();
        } catch (ConnectionException) {
            throw new TransientPublishException($unreachable, 'red');
        }
    }

    private function exceptionFor(Response $response, bool $read): ConnectorException
    {
        $status = $response->status();
        $json = $response->json();
        $json = is_array($json) ? $json : [];
        $label = $this->network()->label();
        $detail = $this->errorDetail($json);
        $detail = is_scalar($detail) ? mb_substr((string) $detail, 0, 300) : 'respuesta inesperada';
        Log::log($read ? 'debug' : 'warning', $this->network()->value.($read ? '.read_error' : '.api_error'), ['status' => $status, 'code' => $this->errorCode($json)]);

        return match (true) {
            $status === 401 => new ReconnectRequiredException($label.' rechazo las credenciales ('.$detail.'). Reconecta la cuenta.'),
            $status === 429 => new QuotaExceededException($label.' limito las peticiones de la app ('.$detail.').', $this->retryAt($response), 'rate_limit'),
            $status === 403 => new PermanentPublishException($this->forbiddenMessage($detail), 'permisos'),
            $status >= 500, $status === 408 => new TransientPublishException($label.' no esta disponible temporalmente ('.$detail.').', $this->network()->value.'_no_disponible'),
            default => new PermanentPublishException($label.' rechazo la publicacion: '.$detail, 'rechazada'),
        };
    }
}
