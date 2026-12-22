<?php

namespace App\Services\Auth;

use App\Models\OAuthAuthCode;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\CalendarFeed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cambio de contraseña y credenciales que caen con ella (CWE-613). La contraseña nueva cierra las demás sesiones (las compara
 * `AuthenticateSession` en cada petición) y la rotación de `remember_token` inutiliza sus cookies «Recordarme».
 */
class PasswordChange
{
    public function __construct(private readonly CalendarFeed $calendar, private readonly AuditLog $audit) {}

    /** Desde el perfil: las claves de API y los asistentes conectados solo se cierran si la persona lo pide. */
    public function change(User $user, string $password, bool $revokeAccess): void
    {
        $this->apply($user, $password, $revokeAccess, 'auth.password.changed');
    }

    /** Restablecimiento por correo: puede ser la respuesta a un robo, así que se cierra todo acceso previo. */
    public function reset(User $user, string $password): void
    {
        $this->apply($user, $password, true, 'auth.password.reset');
    }

    private function apply(User $user, string $password, bool $revokeAccess, string $action): void
    {
        DB::transaction(function () use ($user, $password, $revokeAccess): void {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            // El enlace .ics del calendario también es una credencial.
            $this->calendar->revoke($user);
            if ($revokeAccess) {
                // Primero los códigos: un canje a medias termina antes y su token cae con los demás.
                OAuthAuthCode::query()->where('user_id', $user->id)->whereNull('used_at')->update(['used_at' => now()]);
                $user->tokens()->delete();
            }
        });
        $this->audit->record($user, $action, AuditLog::OK, 'user', $user->id, $revokeAccess ? 'Claves de API y asistentes cerrados' : null, 'web');
    }
}
