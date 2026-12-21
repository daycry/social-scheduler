<?php

namespace App\Services\Auth;

use App\Http\Controllers\Auth\SocialLoginController;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Salida hacia Google o Facebook. El motivo del viaje queda en la sesion (`social.intent`) y el callback lo consume: con el `state` de
 * Socialite, cada salida vale para una sola vuelta de la misma sesion.
 */
class SocialRedirect
{
    public const LOGIN = 'login';

    public const LINK = 'link';

    public const CONFIRM = 'confirm';

    public function to(Request $request, string $provider, string $intent): Response
    {
        abort_unless(SocialLoginController::enabled($provider), 404);

        $request->session()->put('social.intent', $intent);

        $redirect = Socialite::driver($provider.'-login')->redirect();

        // Inertia no sigue una redireccion a otro origen por XHR: location fuerza la navegacion completa.
        return $request->header('X-Inertia') ? Inertia::location($redirect->getTargetUrl()) : $redirect;
    }
}
