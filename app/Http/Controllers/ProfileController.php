<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Auth\SocialLoginController;
use App\Http\Requests\Auth\ConfirmPasswordRequest;
use App\Http\Requests\ProfileUpdateRequest;
use App\Services\Auth\ProfileUpdate;
use App\Services\TwoFactor\TotpService;
use App\Support\EncryptedHistory;
use App\Support\PasswordConfirmation;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request, TotpService $totp): Response
    {
        $user = $request->user();
        $pending = $user->two_factor_secret !== null && ! $user->hasTwoFactorEnabled();
        // El secreto pendiente solo se sirve con la contrasena confirmada hace poco (como las rutas de gestion, bajo
        // `password.confirm`): una sesion robada o abierta en otro dispositivo no puede leer la semilla de la activacion.
        $passwordConfirmed = PasswordConfirmation::isRecent($request);
        $revealSetup = $pending && $passwordConfirmed;

        // El historial del navegador guarda las props cifradas (secreto QR / codigos). El cifrado usa crypto.subtle, que
        // solo existe en contexto seguro: en http (salvo localhost) Inertia no podria escribir el historial y la pagina
        // se quedaria colgada, asi que alli no se activa (y entonces no hay secreto que proteger en transito tampoco).
        EncryptedHistory::enable($request);

        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => session('status'),
            // Solo estado: el secreto y los codigos nunca van en props normales.
            'twoFactor' => [
                'enabled' => $request->user()->hasTwoFactorEnabled(),
                'pending' => $pending,
                // Pendiente pero sin confirmacion reciente: la UI pide la contrasena para volver a mostrar el QR.
                'setupLocked' => $pending && ! $revealSetup,
                'recoveryRemaining' => count($request->user()->two_factor_recovery_codes ?? []),
            ],
            // Activacion a medias: el secreto sale del propio usuario (cifrado en BD), nunca de un flash de sesion.
            'twoFactorSetup' => $revealSetup ? [
                'secret' => $user->two_factor_secret,
                'qrSvg' => $totp->qrSvg($user, $user->two_factor_secret),
            ] : null,
            // Los codigos en claro viajan una sola vez (flash).
            'recoveryCodes' => session('recoveryCodes'),
            // Cuentas vinculadas (login social): solo lo que pinta la lista. `enabled` = proveedor con credenciales.
            'socialAccounts' => collect(SocialLoginController::PROVIDERS)->map(function (string $provider) use ($user) {
                $identity = $user->socialIdentities()->where('provider', $provider)->whereNull('blocked_at')->first();

                return [
                    'provider' => $provider,
                    'enabled' => SocialLoginController::enabled($provider),
                    'linked' => $identity !== null,
                    'email' => $identity?->email,
                    'linked_at' => $identity?->linked_at?->toIso8601String(),
                ];
            })->all(),
            // Passkeys: solo lo que pinta la lista (nada de credential_id, clave publica ni contador). `confirmed` dice si
            // el alta/renombrado/borrado (y el cambio de correo) pasan ya por `password.confirm` o hay que confirmar antes (sin 423 visible).
            'passkeys' => [
                'confirmed' => $passwordConfirmed,
                'items' => $user->passkeys()->orderBy('created_at')->orderBy('id')->get(['id', 'uuid', 'name', 'created_at', 'last_used_at'])
                    ->map(fn ($p) => [
                        'id' => $p->uuid,
                        'name' => $p->name,
                        'created_at' => $p->created_at?->toIso8601String(),
                        'last_used_at' => $p->last_used_at?->toIso8601String(),
                    ])->all(),
            ],
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request, ProfileUpdate $profile): RedirectResponse
    {
        $profile->apply($request->user(), $request->validated(), $request->ip());

        return Redirect::route('profile.edit');
    }

    /** Pide confirmar la identidad (la ruta va tras `password.confirm`) y vuelve al perfil, al campo del correo. */
    public function changeEmail(): RedirectResponse
    {
        return Redirect::route('profile.edit', ['email' => 'change']);
    }

    public function updateTheme(Request $request): RedirectResponse
    {
        $data = $request->validate(['theme' => ['required', 'string', Rule::in(['system', 'light', 'dark'])]]);
        $request->user()->forceFill($data)->save();

        return back()->with('success', 'Tema guardado.');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(ConfirmPasswordRequest $request): RedirectResponse
    {
        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
