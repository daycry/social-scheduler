<?php

namespace App\Services\Studio;

use App\Models\Studio\DesignExport;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** Tope de exportaciones en curso por persona (`studio.batch.max_active`), común a exportar, reintentar y lanzar un lote por cualquier vía. */
class StudioExportCapacity
{
    /**
     * Comprueba que caben `$count` exportaciones más. Va dentro de la transacción que las crea: el bloqueo de la fila del usuario
     * ordena las peticiones simultáneas hasta que esa transacción termina.
     */
    public function reserve(User $user, int $count = 1, string $field = 'export'): void
    {
        User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        if (! $this->hasRoom($user, $count)) {
            throw ValidationException::withMessages([$field => ['Hay demasiadas exportaciones en curso. Espera a que termine alguna antes de pedir más.']]);
        }
    }

    /** Con la fila del usuario ya bloqueada, si caben `$count` más. Sirve a quien prefiere esperar en vez de rechazar. */
    public function hasRoom(User $user, int $count = 1): bool
    {
        return DesignExport::ownedBy($user->id)->whereIn('status', ['pending', 'processing'])->count() + $count <= (int) config('studio.batch.max_active', 24);
    }
}
