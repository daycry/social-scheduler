<?php

namespace App\Connectors\LinkedIn;

use App\Connectors\Exceptions\ConnectorException;
use App\Connectors\Exceptions\ReconnectRequiredException;
use App\Connectors\Network;
use App\Connectors\Support\ApiClient;
use App\Connectors\Support\OAuth2Tokens;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Cliente HTTP de LinkedIn (T-18): OAuth 2.0 en `social.linkedin.auth_host` y API REST versionada en `social.linkedin.api_host`
 * (cabeceras `LinkedIn-Version` y `X-Restli-Protocol-Version: 2.0.0`). Errores y transporte: `ApiClient`.
 */
class LinkedInClient extends ApiClient
{
    /**
     * Intercambio en `/oauth/v2/accessToken` (codigo o refresco).
     *
     * @return array<string, mixed>
     */
    public function token(#[\SensitiveParameter] array $params): array
    {
        return OAuth2Tokens::request(
            $this->network(),
            fn (PendingRequest $http) => $http->asForm()->post(rtrim((string) config('social.linkedin.auth_host'), '/').'/oauth/v2/accessToken', $params),
            function (Response $response, array $json): ConnectorException {
                $error = (string) ($json['error'] ?? '');
                $detail = mb_substr((string) ($json['error_description'] ?? ($error !== '' ? $error : 'respuesta inesperada')), 0, 200);

                return match (true) {
                    $response->status() === 401, in_array($error, ['invalid_grant', 'invalid_token'], true) => new ReconnectRequiredException('LinkedIn rechazó las credenciales ('.$detail.'). Reconecta la cuenta.'),
                    $response->serverError(), $response->status() === 429 => new ConnectorException('LinkedIn no está disponible temporalmente ('.$detail.').'),
                    default => new ConnectorException('LinkedIn rechazó la conexión: '.$detail),
                };
            },
        );
    }

    /**
     * Sube bytes a la URL de subida que dio LinkedIn (PUT). Devuelve la cabecera `ETag` (partes de video).
     *
     * @param  array<string, string>  $headers  cabeceras extra (la portada de video lleva `media-type-family: STILLIMAGE`)
     */
    public function upload(string $url, string $bytes, #[\SensitiveParameter] string $token, array $headers = [], ?float $timeout = null): ?string
    {
        $response = $this->accepted($this->sendUpload($url, $timeout ?? (float) config('social.linkedin.upload_timeout', 60), 'la media', fn (PendingRequest $http) => $http
            ->withToken($token)->withHeaders($headers)->withBody($bytes, 'application/octet-stream')->put($url)));

        $etag = trim($response->header('ETag'), '"');

        return $etag !== '' ? $etag : null;
    }

    protected function network(): Network
    {
        return Network::LinkedIn;
    }

    protected function baseUrl(): string
    {
        return rtrim((string) config('social.linkedin.api_host'), '/');
    }

    protected function headers(): array
    {
        return ['LinkedIn-Version' => (string) config('social.linkedin.api_version'), 'X-Restli-Protocol-Version' => '2.0.0'];
    }

    protected function uploadDomains(): array
    {
        return ['linkedin.com', 'licdn.com'];
    }

    protected function forbiddenMessage(string $detail): string
    {
        return 'Faltan permisos en LinkedIn para esta acción ('.$detail.'). Para páginas hace falta la aprobación de Community Management; revisa los permisos y vuelve a conectar.';
    }

    protected function errorDetail(array $json): mixed
    {
        return $json['message'] ?? $json['error_description'] ?? null;
    }

    protected function errorCode(array $json): mixed
    {
        return $json['serviceErrorCode'] ?? null;
    }
}
