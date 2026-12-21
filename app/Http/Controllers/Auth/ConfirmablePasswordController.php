<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ConfirmPasskeyRequest;
use App\Http\Requests\Auth\ConfirmPasswordRequest;
use App\Services\AuditLog;
use App\Services\Auth\SocialIdentityResolver;
use App\Services\Auth\SocialRedirect;
use App\Services\Passkeys\PasskeyFailure;
use App\Services\Passkeys\PasskeyGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Confirmacion de identidad que pide `password.confirm`: con la contrasena, con una passkey de la cuenta o volviendo a pasar por un
 * proveedor ya vinculado (la vuelta la atiende SocialLoginController). Las tres valen lo mismo y devuelven a la accion pedida.
 */
class ConfirmablePasswordController extends Controller
{
    public function __construct(
        private readonly SocialIdentityResolver $identities,
        private readonly PasskeyGateway $passkeys,
        private readonly AuditLog $audit,
    ) {}

    public function show(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Auth/ConfirmPassword', [
            'socialProviders' => array_values(array_filter(
                SocialLoginController::PROVIDERS,
                fn (string $provider) => SocialLoginController::enabled($provider) && $this->identities->isLinked($user, $provider),
            )),
            'hasPasskeys' => $user->passkeys()->exists(),
        ]);
    }

    public function store(ConfirmPasswordRequest $request): RedirectResponse
    {
        $request->session()->passwordConfirmed();

        return redirect()->intended(route('dashboard', absolute: false));
    }

    public function passkeyOptions(Request $request): JsonResponse
    {
        return response()->json(['options' => $this->passkeys->confirmationOptions($request->user())]);
    }

    public function passkey(ConfirmPasskeyRequest $request): JsonResponse
    {
        try {
            $this->passkeys->confirm($request->user(), $request->validated('credential'));
        } catch (PasskeyFailure $e) {
            $this->audit->record($request->user(), 'auth.passkey.confirm_failed', AuditLog::DENIED, 'passkey', null, $e->reason, 'web');

            return response()->json($e->payload(), $e->status());
        }

        $request->session()->passwordConfirmed();

        return response()->json(['redirect' => redirect()->intended(route('dashboard', absolute: false))->getTargetUrl()]);
    }

    public function social(Request $request, SocialRedirect $redirect, string $provider): HttpResponse
    {
        abort_unless($this->identities->isLinked($request->user(), $provider), 404);

        return $redirect->to($request, $provider, SocialRedirect::CONFIRM);
    }
}
