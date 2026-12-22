<?php

namespace App\Jobs\Concerns;

use Illuminate\Support\Facades\Log;

/**
 * Espera a que la red vuelva a responder sin convertir la espera en un fallo: cada `release()` gasta un intento, y liberar en el ultimo
 * mandaria el trabajo a `failed_jobs` y gastaria el aviso de salud de la hora. Solo para trabajos que una pasada posterior repite.
 */
trait ReleasesWithinTries
{
    protected function retryLater(int $delay): void
    {
        if ($this->attempts() >= $this->tries) {
            Log::warning('queue.retries_exhausted', ['job' => class_basename(static::class), 'key' => $this->uniqueId(), 'attempts' => $this->attempts()]);

            return;
        }

        $this->release($delay);
    }
}
