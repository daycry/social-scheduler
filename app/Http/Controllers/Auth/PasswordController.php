<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\UpdatePasswordRequest;
use App\Services\Auth\PasswordChange;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

class PasswordController extends Controller
{
    /** Cambia la contraseña, cierra las demás sesiones y mantiene abierta la actual (con su «Recordarme», si lo tenía). */
    public function update(UpdatePasswordRequest $request, PasswordChange $passwords): RedirectResponse
    {
        $user = $request->user();
        $passwords->change($user, $request->validated('password'), $request->boolean('revoke_access'));

        $guard = Auth::guard('web');
        $guard->login($user, $request->cookies->has($guard->getRecallerName()));

        return back();
    }
}
