<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Notifications\AccountEmailChanged;
use App\Services\AuditLog;
use App\Services\ServiceThrottle;
use Illuminate\Support\Facades\Notification;

/** Datos del perfil. Un correo nuevo queda sin verificar y la direccion anterior, si estaba verificada, recibe un aviso por si no lo cambio su dueno. */
class ProfileUpdate
{
    public function __construct(private readonly AuditLog $audit) {}

    /** @param  array<string, mixed>  $data */
    public function apply(User $user, array $data, ?string $ip): void
    {
        $previous = $user->hasVerifiedEmail() ? $user->email : null;
        $user->fill($data);
        $emailChanged = $user->isDirty('email');
        if ($emailChanged) {
            ServiceThrottle::hit($user, 'email-change', (int) config('rate_limits.email_change'));
            $user->email_verified_at = null;
        }
        $user->save();

        if ($emailChanged) {
            $this->audit->record($user, 'auth.email.changed', AuditLog::OK, 'user', $user->id, null, 'web');
        }
        if ($emailChanged && $previous !== null) {
            Notification::route('mail', $previous)->notify(new AccountEmailChanged(now()->format('d/m/Y H:i'), $ip));
        }
    }
}
