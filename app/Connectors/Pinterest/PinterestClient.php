<?php

namespace App\Connectors\Pinterest;

use App\Connectors\Exceptions\ConnectorException;
use App\Connectors\Exceptions\ReconnectRequiredException;
use App\Connectors\Network;
use App\Connectors\Support\ApiClient;
use App\Connectors\Support\KnownSizeStream;
use App\Connectors\Support\OAuth2Tokens;
use Carbon\CarbonInterface;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Cliente HTTP de la API v5 de Pinterest (T-18). OAuth en `social.pinterest.auth_host` (autorizar) y `api_host/v5/oauth/token` (canje y
 * refresco, con `Authorization: Basic base64(id:secreto)`). Errores y transporte: `ApiClient`.
 */
class PinterestClient extends ApiClient
{
    /** @return array<string, mixed> */
    public function token(#[\SensitiveParameter] array $params): array
    {
        return OAuth2Tokens::request(
            $this->network(),
            fn (PendingRequest $http) => $http->withBasicAuth((string) config('services.pinterest.client_id'), (string) config('services.pinterest.client_secret'))
                ->asForm()->post($this->baseUrl().'/v5/oauth/token', $params),
            function (Response $response, array $json): ConnectorException {
                $detail = mb_substr((string) ($json['message'] ?? $json['error_description'] ?? $json['error'] ?? 'respuesta inesperada'), 0, 200);

                return match (true) {
                    $response->status() === 401, in_array($json['error'] ?? null, ['invalid_grant', 'invalid_refresh_token'], true) => new ReconnectRequiredException('Pinterest rechazó las credenciales ('.$detail.'). Reconecta la cuenta.'),
                    $response->serverError(), $response->status() === 429 => new ConnectorException('Pinterest no está disponible temporalmente ('.$detail.').'),
                    default => new ConnectorException('Pinterest rechazó la conexión: '.$detail),
                };
            },
        );
    }

    /**
     * Sube el video a la URL prefirmada que dio `POST /v5/media` (multipart: primero los campos de `upload_parameters`, el fichero al final).
     *
     * @param  array<string, scalar>  $parameters
     * @param  resource  $stream  flujo del video (nunca su contenido en un string: ver PinterestPublisher)
     * @param  int  $size  tamano REAL en bytes (un stream remoto no lo declara) y $timeout ya acotado al presupuesto del paso
     */
    public function upload(string $url, array $parameters, $stream, string $mime, int $size, int $timeout): void
    {
        $parts = [];
        foreach ($parameters as $name => $value) {
            $parts[] = ['name' => (string) $name, 'contents' => (string) $value];
        }
        $parts[] = ['name' => 'file', 'contents' => new KnownSizeStream(Utils::streamFor($stream), $size), 'filename' => 'video', 'headers' => ['Content-Type' => $mime]];

        $response = $this->sendUpload($url, max(1, $timeout), 'el video', fn (PendingRequest $http) => $http->asMultipart()->post($url, $parts));

        if (in_array($response->status(), [400, 403, 404, 410], true)) {
            throw new PinterestUploadRejectedException($response->status());
        }
        $this->accepted($response);
    }

    protected function network(): Network
    {
        return Network::Pinterest;
    }

    protected function baseUrl(): string
    {
        return rtrim((string) config('social.pinterest.api_host'), '/');
    }

    protected function uploadDomains(): array
    {
        return ['amazonaws.com', 'pinterest.com', 'pinimg.com'];
    }

    protected function forbiddenMessage(string $detail): string
    {
        return 'Pinterest negó el permiso ('.$detail.'). Las apps nuevas están en acceso de prueba (solo sandbox) hasta que Pinterest las aprueba; revisa los permisos y vuelve a conectar.';
    }

    protected function errorDetail(array $json): mixed
    {
        return $json['message'] ?? null;
    }

    protected function errorCode(array $json): mixed
    {
        return $json['code'] ?? null;
    }

    protected function retryAt(Response $response): ?CarbonInterface
    {
        $retry = $response->header('Retry-After');

        return ctype_digit($retry) ? now()->addSeconds(min((int) $retry, 86400)) : null;
    }
}
