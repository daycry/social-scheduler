<?php

namespace App\Connectors\Exceptions;

/** La red rechaza el contenido de forma definitiva (formato, permisos, politica): no se reintenta. */
class PermanentPublishException extends PublishException
{
    /** `sin_id`: la red acepto el envio pero no devolvio su identificador. */
    public function mayHaveBeenSent(): bool
    {
        return $this->errorCode === 'sin_id';
    }
}
