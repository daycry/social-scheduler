<?php

namespace App\Support;

/** Colas que se vigilan (`app:queue-probe`, `app:health` y el estado del sistema), a partir del mapa de `config/queue.php`. */
final class Queues
{
    /** Se vigilan siempre, aunque un QUEUE_NAMES anterior no las liste: sin worker, su trabajo se queda parado sin aviso. */
    private const ALWAYS = ['uploads', 'notifications', 'background', 'media', 'studio_render', 'exports'];

    /** @return list<string> */
    public static function monitored(): array
    {
        $always = array_map(fn (string $key): string => (string) config("queue.map.$key"), self::ALWAYS);

        return array_values(array_unique([...(array) config('queue.names', []), ...$always]));
    }
}
