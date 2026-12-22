<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Envía el enlace de restablecimiento con un tope por correo, común a todas las IP. Pasado el tope no envía nada y no avisa: quien lo
 * pide recibe siempre la misma respuesta, y nadie puede usar el tope para bloquear la recuperación de otra persona.
 */
class PasswordResetLink
{
    public function send(string $email): void
    {
        $key = 'password-reset-link:'.hash('sha256', Str::lower($email));
        if (RateLimiter::increment($key, 60) <= (int) config('rate_limits.password_reset_links')) {
            Password::sendResetLink(['email' => $email]);
        }
    }
}
