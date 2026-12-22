<?php

namespace App\Connectors\Google;

use App\Connectors\Exceptions\ConnectorException;
use App\Connectors\Exceptions\PermanentPublishException;
use App\Connectors\Exceptions\PublishException;
use App\Connectors\Exceptions\QuotaExceededException;
use App\Connectors\Exceptions\ReconnectRequiredException;
use App\Connectors\Exceptions\TransientPublishException;
use App\Connectors\Meta\CompetitorNotFound;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * Traduccion de los errores de las API de YouTube (Data y Analytics) a excepciones del dominio, con una funcion por uso: la misma respuesta
 * no significa lo mismo al publicar que al leer. Un 401 al publicar pide reconectar; al leer competidores o estadisticas es pasajero (el
 * access token pudo caducar entre renovaciones), porque marcar el canal bloquearia sus subidas programadas.
 */
final class YouTubeErrors
{
    /** `error_code` de la lista de subidas de un canal que aun no ha subido nada (404 `playlistNotFound`). */
    public const NO_UPLOADS = 'canal_sin_subidas';

    private const DAILY_QUOTA = ['quotaExceeded', 'dailyLimitExceeded'];

    /** Tope de ritmo POR USUARIO y corto: se reintenta con espera, no agota el cupo del dia. */
    private const RATE_LIMIT = ['rateLimitExceeded', 'userRateLimitExceeded'];

    /** Motivo que da Google (`quotaExceeded`, `commentsDisabled`, `PERMISSION_DENIED`...); cadena vacia si no da ninguno. */
    public static function reason(Response $response): string
    {
        return (string) ($response->json('error.errors.0.reason') ?? $response->json('error.status') ?? '');
    }

    /** ¿Rechaza Google un comentario porque el video los tiene desactivados o no existe? */
    public static function commentsClosed(Response $response): bool
    {
        return in_array(self::reason($response), ['commentsDisabled', 'videoNotFound'], true);
    }

    public static function publishing(Response $response, YouTubeQuota $quota): PublishException|ReconnectRequiredException
    {
        $status = $response->status();
        $reason = self::logged($response, 'youtube.publish_error');
        $message = (string) ($response->json('error.message') ?? 'respuesta inesperada');

        return match (true) {
            $status === 401 => new ReconnectRequiredException('YouTube rechazó las credenciales ('.($reason ?: $status).'). Reconecta el canal.'),
            in_array($reason, self::RATE_LIMIT, true) => new TransientPublishException('YouTube limitó temporalmente el ritmo de peticiones; se reintentará.', 'youtube_limite_ritmo'),
            in_array($reason, self::DAILY_QUOTA, true) => self::dailyQuota($quota, $reason),
            $reason === 'uploadLimitExceeded' => new QuotaExceededException('El canal alcanzó su límite diario de subidas de YouTube.', now()->addDay()),
            $status === 403 => new PermanentPublishException('YouTube no permite publicar con esta cuenta ('.($reason ?: $message).'). Revisa los permisos y vuelve a conectar el canal.', 'permisos'),
            $status >= 500, $status === 429 => self::unavailable($reason ?: (string) $status),
            default => new PermanentPublishException('YouTube rechazó la publicación: '.$message, $reason === 'playlistNotFound' ? self::NO_UPLOADS : 'rechazada'),
        };
    }

    public static function readingCompetitor(Response $response, YouTubeQuota $quota): PublishException|CompetitorNotFound
    {
        $status = $response->status();
        $reason = self::logged($response, 'youtube.competitor_error');
        $after = (int) $response->header('Retry-After');

        return match (true) {
            $status === 401 => new TransientPublishException('YouTube rechazó el token (puede haber caducado); se reintentará tras renovarlo.', 'youtube_token_caducado'),
            in_array($reason, [...self::DAILY_QUOTA, 'RESOURCE_EXHAUSTED'], true) => self::dailyQuota($quota, $reason),
            // 429 sin motivo de cupo diario: ritmo por usuario o proyecto; se reintenta con la espera que pida Google.
            $status === 429, in_array($reason, self::RATE_LIMIT, true) => new QuotaExceededException('YouTube limitó temporalmente el ritmo de peticiones; se reintentará.', $after > 0 ? now()->addSeconds($after) : null, 'youtube_limite_ritmo'),
            $status === 404, in_array($reason, ['channelNotFound', 'playlistNotFound'], true) => new CompetitorNotFound('No encontramos ese canal de YouTube o no tiene videos públicos.'),
            $status >= 500 => self::unavailable($reason ?: (string) $status),
            $status === 403 => new PermanentPublishException('YouTube no permite consultar canales con esta cuenta ('.($reason ?: 'prohibido').'). Revisa los permisos y vuelve a conectar el canal.', 'permisos'),
            default => new PermanentPublishException('YouTube rechazó la consulta: '.mb_substr((string) $response->json('error.message'), 0, 200), 'rechazada'),
        };
    }

    /** Permanente (permiso sin conceder, API no habilitada, metrica no admitida) = dato «no disponible»; no rompe el resto. */
    public static function readingAnalytics(Response $response): PublishException
    {
        $status = $response->status();
        $reason = self::logged($response, 'youtube.analytics_error') ?: (string) $status;

        return $status >= 500 || $status === 401 || $status === 429 || in_array($reason, ['quotaExceeded', ...self::RATE_LIMIT, 'backendError'], true)
            ? self::unavailable($reason)
            : new PermanentPublishException('YouTube Analytics rechazó la consulta ('.$reason.').', $reason);
    }

    public static function readingChannels(Response $response): ConnectorException
    {
        $reason = self::logged($response, 'google.channels_error') ?: (string) $response->status();

        return new ConnectorException('YouTube rechazó la consulta del canal ('.$reason.'). Revisa que la API de YouTube Data este habilitada en el proyecto de Google.');
    }

    private static function logged(Response $response, string $event): string
    {
        $reason = self::reason($response);
        Log::warning($event, ['status' => $response->status(), 'reason' => $reason]);

        return $reason;
    }

    private static function dailyQuota(YouTubeQuota $quota, string $reason): QuotaExceededException
    {
        $quota->markExhausted();

        return new QuotaExceededException('YouTube informa de que se agotó el cupo de la API ('.$reason.').', $quota->resetsAt());
    }

    private static function unavailable(string $detail): TransientPublishException
    {
        return new TransientPublishException('YouTube no está disponible temporalmente ('.$detail.').', 'youtube_no_disponible');
    }
}
