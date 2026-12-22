<?php

namespace App\Connectors\Exceptions;

use Throwable;

/**
 * Un envio anterior pudo salir y la red no deja comprobarlo (permiso retirado, dato que falta). Esperar no lo arregla y publicar otra vez puede
 * duplicar: el destino falla con la causa y decide el usuario («Ya está publicado» o «Publicar igualmente»).
 */
class UnverifiablePublishException extends PermanentPublishException
{
    public const CODE = 'no_verificable';

    public function __construct(string $network, string $reason, ?Throwable $previous = null)
    {
        parent::__construct(
            "No se ha podido comprobar en $network si la publicación ya salió: ".mb_substr(rtrim($reason, '. '), 0, 280).'. Míralo en la red: si está, pulsa «Ya está publicado»; si no, «Publicar igualmente».',
            self::CODE,
            $previous,
        );
    }

    public function mayHaveBeenSent(): bool
    {
        return true;
    }
}
