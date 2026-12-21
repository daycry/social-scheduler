<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;

/** Si la sesión confirmó la contraseña hace poco, con el mismo criterio que el middleware `password.confirm`: la interfaz la pide antes de actuar. */
class PasswordConfirmation
{
    public static function isRecent(Request $request): bool
    {
        return Date::now()->unix() - (int) $request->session()->get('auth.password_confirmed_at', 0) <= (int) config('auth.password_timeout', 10800);
    }
}
