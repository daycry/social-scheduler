<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\PasswordResetLinkRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Password;
use Inertia\Inertia;
use Inertia\Response;

use function Illuminate\Support\defer;

class PasswordResetLinkController extends Controller
{
    /**
     * Display the password reset link request view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/ForgotPassword', [
            'status' => session('status'),
        ]);
    }

    /**
     * Pide el enlace de restablecimiento. La respuesta es siempre la misma y sale antes de buscar la cuenta y enviar el correo: ni el
     * texto ni el tiempo dicen si la dirección está registrada.
     */
    public function store(PasswordResetLinkRequest $request): RedirectResponse
    {
        $credentials = $request->validated();
        defer(fn () => Password::sendResetLink($credentials));

        return back()->with('status', __('passwords.sent'));
    }
}
