<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API v1 y MCP: la cuenta de la clave debe tener el correo verificado. El `verified` de Laravel no sirve aquí: sin cabecera
 * `Accept: application/json` redirige a la página web de verificación, que un cliente de API no puede seguir.
 */
class RequireVerifiedEmail
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()->hasVerifiedEmail(), 403, 'Verifica tu correo electrónico en la aplicación web antes de usar esta clave.');

        return $next($request);
    }
}
