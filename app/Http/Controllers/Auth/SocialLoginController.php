<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\SocialIdentity;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\Auth\LoginFlow;
use App\Services\Auth\SocialIdentityResolver;
use App\Services\Auth\SocialRedirect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Contracts\User as SocialUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Login social (Google y Facebook) solo para cuentas existentes (ADR-004). Sustituye a la contrasena, no al 2FA:
 * el cierre lo hace LoginFlow, que con 2FA deja el reto pendiente. Nunca crea usuarios. Con credenciales vacias
 * el proveedor esta desactivado (404). Un unico callback sin `guest` que se bifurca por `social.intent`.
 */
class SocialLoginController extends Controller
{
    public const PROVIDERS = [SocialIdentity::GOOGLE, SocialIdentity::FACEBOOK];

    public function __construct(
        private readonly SocialIdentityResolver $resolver,
        private readonly LoginFlow $loginFlow,
        private readonly AuditLog $audit,
    ) {}

    /** Tiene credenciales el proveedor de login? Vacias = desactivado (boton oculto, ruta 404). */
    public static function enabled(string $provider): bool
    {
        $config = config('services.'.$provider.'_login');

        return in_array($provider, self::PROVIDERS, true)
            && is_array($config)
            && filled($config['client_id'] ?? null)
            && filled($config['client_secret'] ?? null);
    }

    public function redirect(Request $request, SocialRedirect $redirect, string $provider): Response
    {
        return $redirect->to($request, $provider, SocialRedirect::LOGIN);
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        abort_unless(self::enabled($provider), 404);

        $response = match ($request->session()->pull('social.intent')) {
            SocialRedirect::LINK => $this->handleLink($request, $provider),
            SocialRedirect::CONFIRM => $this->handleConfirm($request, $provider),
            default => $this->handleLogin($request, $provider),
        };

        // Facebook anade el fragmento `#_=_` a la URL de retorno y el navegador lo hereda en las redirecciones sin
        // fragmento propio: un `#` vacio lo sustituye y la URL final queda limpia.
        if ($provider === SocialIdentity::FACEBOOK && ! str_contains($response->getTargetUrl(), '#')) {
            $response->setTargetUrl($response->getTargetUrl().'#');
        }

        return $response;
    }

    /** Vincular desde el perfil: exige la sesion iniciada (la contrasena se confirmo al pedir el enlace). */
    private function handleLink(Request $request, string $provider): RedirectResponse
    {
        $user = $request->user();
        if ($user === null) {
            return $this->sessionExpired();
        }

        $name = $this->name($provider);
        $social = $this->fetchUser($request, $provider, 'profile.edit', 'social', $user, 'social.linked');
        if ($social instanceof RedirectResponse) {
            return $social;
        }

        $result = $this->resolver->link($user, $provider, $social);

        return match ($result) {
            SocialIdentityResolver::LINKED, SocialIdentityResolver::RELINKED, SocialIdentityResolver::ALREADY => redirect()->route('profile.edit')->with('status', "{$name} vinculado a tu cuenta."),
            SocialIdentityResolver::OTHER_IDENTITY => redirect()->route('profile.edit')->withErrors(['social' => "Ya tienes otra cuenta de {$name} vinculada. Desvincúlala primero."]),
            default => redirect()->route('profile.edit')->withErrors(['social' => "Esa cuenta de {$name} no se puede vincular: ya está en uso."]),
        };
    }

    /**
     * Confirmar la identidad (`password.confirm`) de quien ya tiene la sesion: solo vale la cuenta del proveedor que tiene vinculada.
     * No inicia sesion, no vincula y no crea nada.
     */
    private function handleConfirm(Request $request, string $provider): RedirectResponse
    {
        $user = $request->user();
        if ($user === null) {
            return $this->sessionExpired();
        }

        $social = $this->fetchUser($request, $provider, 'password.confirm', 'social', $user, 'auth.social.confirmed');
        if ($social instanceof RedirectResponse) {
            return $social;
        }

        if (! $this->resolver->confirms($user, $provider, $social)) {
            return redirect()->route('password.confirm')->withErrors(['social' => "Esa cuenta de {$this->name($provider)} no es la que tienes vinculada. Usa la vinculada o confirma de otra forma."]);
        }

        $request->session()->passwordConfirmed();

        return redirect()->intended(route('dashboard', absolute: false));
    }

    private function handleLogin(Request $request, string $provider): RedirectResponse
    {
        // Ya con sesion (p. ej. una pestana vieja): no hay nada que iniciar.
        if (Auth::check()) {
            return redirect()->intended(route('dashboard', absolute: false));
        }

        $social = $this->fetchUser($request, $provider);
        if ($social instanceof RedirectResponse) {
            return $social;
        }

        $resolution = $this->resolver->resolve($provider, $social);

        if (! $resolution->accepted()) {
            $this->audit->record(null, 'auth.social.login', AuditLog::DENIED, 'social_identity', null, 'provider='.$provider.';motivo='.$resolution->reason, 'web');

            return $this->rejected();
        }

        $user = $resolution->user;
        $this->audit->record($user, 'auth.social.login', AuditLog::OK, 'social_identity', $resolution->identity?->id, 'provider='.$provider.($user->hasTwoFactorEnabled() ? ';2fa=pendiente' : ''), 'web');

        return $this->loginFlow->complete($request, $user, false, $provider);
    }

    /**
     * Canjea el code por el usuario del proveedor. Cada fallo conocido (el usuario cancela, `state` caducado o
     * invalido, proveedor caido) vuelve a /login con un mensaje legible y sin 500. Del error solo se registra la
     * clase: el mensaje de Guzzle incluye la URL con el code.
     */
    private function fetchUser(Request $request, string $provider, string $back = 'login', string $errorKey = 'email', ?User $user = null, string $action = 'auth.social.login'): SocialUser|RedirectResponse
    {
        $name = $this->name($provider);

        if ($request->query('error') !== null || $request->query('error_reason') !== null) {
            return $this->failed($provider, 'cancelled', $back, $errorKey, $user, $action, "Has cancelado el inicio de sesión con {$name}.");
        }

        try {
            return $this->driver($provider)->user();
        } catch (InvalidStateException) {
            return $this->failed($provider, 'invalid_state', $back, $errorKey, $user, $action, 'La sesión de inicio ha caducado, inténtalo de nuevo.');
        } catch (Throwable $e) {
            Log::warning('social.login.provider_error', ['provider' => $provider, 'exception' => $e::class]);

            return $this->failed($provider, 'provider_error', $back, $errorKey, $user, $action, "No se ha podido contactar con {$name}.");
        }
    }

    private function failed(string $provider, string $reason, string $back, string $errorKey, ?User $user, string $action, string $message): RedirectResponse
    {
        $this->audit->record($user, $action, AuditLog::DENIED, 'social_identity', null, 'provider='.$provider.';motivo='.$reason, 'web');

        return redirect()->route($back)->withErrors([$errorKey => $message]);
    }

    private function sessionExpired(): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['email' => 'Tu sesión caducó. Inicia sesión de nuevo.']);
    }

    private function name(string $provider): string
    {
        return $provider === SocialIdentity::GOOGLE ? 'Google' : 'Facebook';
    }

    /** Mismo mensaje para todo rechazo: no revela si el email existe ni por que se rechazo. */
    private function rejected(): RedirectResponse
    {
        return redirect()->route('login')->withErrors([
            'email' => 'No hay ninguna cuenta vinculada a esta identidad. Vincúlala desde tu perfil.',
        ]);
    }

    private function driver(string $provider): Provider
    {
        return Socialite::driver($provider.'-login');
    }
}
