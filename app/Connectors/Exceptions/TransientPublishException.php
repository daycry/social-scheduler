<?php

namespace App\Connectors\Exceptions;

/** Fallo pasajero (5xx, red, timeout). Puede que la red YA haya publicado: el reintento consulta antes de publicar. */
class TransientPublishException extends PublishException
{
    /**
     * Codigos que garantizan que no salio nada: limite de ritmo (la red rechazo la peticion) o fallo previo al envio. Cualquier otro
     * (red, 5xx, un codigo nuevo...) deja la duda: comprobar de mas es barato; no comprobar, duplica.
     */
    private const NOT_SENT = [
        'rate_limit', 'rate_limit_exceeded', 'youtube_limite_ritmo', 'limite_temporal', 'youtube_token_caducado', 'renovacion_credenciales',
        'sin_tiempo', 'lectura_media', 'media_ocupada', 'media_no_lista', 'imagen_procesando', 'cache_subida',
    ];

    public function mayHaveBeenSent(): bool
    {
        return ! in_array($this->errorCode, self::NOT_SENT, true);
    }
}
