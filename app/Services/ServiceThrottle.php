<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Limite por usuario compartido por web, API y MCP (T-19): vive en el servicio, no en la ruta, para que ningun canal lo esquive.
 * Cuenta antes de decidir: una rafaga simultanea no pasa del tope.
 */
class ServiceThrottle
{
    public static function hit(User $user, string $bucket, int $max = 10): void
    {
        $key = 'svc:'.$bucket.':'.$user->id;
        if (RateLimiter::increment($key, 60) > $max) {
            $seconds = max(1, RateLimiter::availableIn($key));
            throw new ThrottleRequestsException(trans_choice('Demasiadas peticiones. Espera :seconds segundo y vuelve a probar.|Demasiadas peticiones. Espera :seconds segundos y vuelve a probar.', $seconds, ['seconds' => $seconds]),
                headers: ['Retry-After' => $seconds]);
        }
    }
}
