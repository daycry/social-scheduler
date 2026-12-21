<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * La contraseña actual de quien tiene la sesión, con un cupo de intentos por persona común a todos los formularios que la piden:
 * una sesión robada no puede usarlos para adivinarla. El intento se cuenta ANTES de comprobar, así una ráfaga simultánea no pasa del cupo.
 */
class CurrentPassword implements ValidationRule
{
    private const MAX_ATTEMPTS = 5;

    private const WINDOW_SECONDS = 60;

    public function __construct(private readonly User $user) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $key = 'current-password:'.$this->user->id;
        if (RateLimiter::increment($key, self::WINDOW_SECONDS) > self::MAX_ATTEMPTS) {
            $seconds = RateLimiter::availableIn($key);
            $fail(trans('auth.throttle', ['seconds' => $seconds, 'minutes' => (int) ceil($seconds / 60)]));

            return;
        }

        if (! is_string($value) || ! Hash::check($value, $this->user->getAuthPassword())) {
            $fail(trans('auth.password'));

            return;
        }

        RateLimiter::clear($key);
    }
}
