<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\RequirePassword;

/**
 * `password.confirm`, solo si la peticion cambia el correo de la cuenta: con el correo se restablece la contrasena, asi que una sesion
 * abierta no basta. Va antes de la validacion: sin confirmar tampoco se sabe si otra cuenta usa esa direccion.
 */
class ConfirmEmailChange extends RequirePassword
{
    public function handle($request, Closure $next, $redirectToRoute = null, $passwordTimeoutSeconds = null)
    {
        // Sin correo no hay cambio: responde la validacion.
        return in_array($request->input('email'), [null, $request->user()->email], true)
            ? $next($request)
            : parent::handle($request, $next, $redirectToRoute, $passwordTimeoutSeconds);
    }
}
