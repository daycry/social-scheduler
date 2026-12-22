<?php

namespace App\Connectors\Support;

use App\Connectors\Exceptions\PermanentPublishException;

/** Comprueba que una URL devuelta por la API de una red apunta a los dominios de esa red antes de usarla o de enviarle nada. */
final class TrustedUrl
{
    /** @param  list<string>  $domains  cada dominio admite tambien sus subdominios */
    public static function isUnder(string $url, array $domains): bool
    {
        $parts = parse_url($url) ?: [];
        $host = strtolower($parts['host'] ?? '');
        if (($parts['scheme'] ?? '') !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return collect($domains)->contains(fn (string $domain) => $host === $domain || str_ends_with($host, '.'.$domain));
    }

    /**
     * La media y el token solo se envian a la propia red: cualquier otra direccion de subida es un fallo permanente.
     *
     * @param  list<string>  $domains
     */
    public static function assertUpload(string $url, array $domains, string $message): void
    {
        if (! self::isUnder($url, $domains)) {
            throw new PermanentPublishException($message, 'url_subida_invalida');
        }
    }
}
