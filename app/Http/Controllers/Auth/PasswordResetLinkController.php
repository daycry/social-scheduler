<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\PasswordResetLinkRequest;
use App\Services\Auth\PasswordResetLink;
use Illuminate\Http\RedirectResponse;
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
    public function store(PasswordResetLinkRequest $request, PasswordResetLink $link): RedirectResponse
    {
        $email = $request->validated('email');
        defer(fn () => $link->send($email));

        return back()->with('status', __('passwords.sent'));
    }
}
