<?php

namespace App\Connectors\Exceptions;

/** Otra pasada del mismo destino se adelanto: esta termina sin tocar nada, porque el resultado lo guarda la otra. */
class SupersededPassException extends ConnectorException
{
    public function __construct()
    {
        parent::__construct('Otra pasada ya está publicando este destino.');
    }
}
