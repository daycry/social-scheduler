<?php

namespace App\Connectors\Support;

use App\Connectors\Exceptions\ConnectorException;
use App\Connectors\Network;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** Peticion de credenciales OAuth 2.0 (canje del codigo y renovacion) y calculo de su caducidad, comunes a todas las redes que los usan. */
final class OAuth2Tokens
{
    /**
     * Pide un token y devuelve la respuesta, que siempre trae `access_token`. Los fallos son `ConnectorException` con mensaje apto para el
     * usuario: los de conexion salen de aqui y los de la red, de `$rejected` (la tabla de errores de cada una). Nunca registra credenciales.
     *
     * @param  Closure(PendingRequest): Response  $call
     * @param  Closure(Response, array<string, mixed>): ConnectorException  $rejected
     * @return array<string, mixed>
     */
    public static function request(Network $network, Closure $call, Closure $rejected): array
    {
        try {
            $response = $call(Http::timeout((int) config('social.http_timeout', 15))->acceptJson());
        } catch (ConnectionException) {
            throw new ConnectorException('No se pudo contactar con '.self::provider($network).'. Se reintentará más tarde.');
        }

        $json = $response->json();
        $json = is_array($json) ? $json : [];
        if ($response->successful() && ! empty($json['access_token'])) {
            return $json;
        }

        $error = $json['error'] ?? null;
        Log::warning($network->value.'.oauth_error', [
            'status' => $response->status(),
            'error' => is_array($error) ? null : $error,
            'code' => is_array($error) ? ($error['code'] ?? null) : ($json['code'] ?? null),
        ]);

        throw $rejected($response, $json);
    }

    /** Caducidad a partir de los segundos que da la red; `null` si no los da o no son positivos (se desconoce, no «caduca ya»). */
    public static function expiresAt(mixed $seconds): ?CarbonImmutable
    {
        return is_numeric($seconds) && (int) $seconds > 0 ? CarbonImmutable::now()->addSeconds((int) $seconds) : null;
    }

    /** La cuenta de YouTube se autoriza en Google. */
    private static function provider(Network $network): string
    {
        return $network === Network::YouTube ? 'Google' : $network->label();
    }
}
