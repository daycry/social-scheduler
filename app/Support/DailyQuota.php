<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Cupos diarios en la tabla `daily_quotas`. El día (Y-m-d) lo pone quien cuenta: cada proveedor lo cierra en su zona horaria. */
final class DailyQuota
{
    /** Días que se conserva un cupo ya cerrado. */
    private const KEEP_DAYS = 7;

    public static function used(string $name, string $day): int
    {
        return (int) self::row($name, $day)->value('used');
    }

    public static function add(string $name, string $day, int $units): void
    {
        DB::table('daily_quotas')->upsert([['name' => $name, 'day' => $day, 'used' => $units]], ['name', 'day'], ['used' => DB::raw('daily_quotas.used + '.$units)]);
    }

    /** Devuelve lo reservado, sin bajar de cero. */
    public static function refund(string $name, string $day, int $units): void
    {
        self::row($name, $day)->update(['used' => DB::raw("CASE WHEN used > $units THEN used - $units ELSE 0 END")]);
    }

    public static function set(string $name, string $day, int $units): void
    {
        DB::table('daily_quotas')->upsert([['name' => $name, 'day' => $day, 'used' => $units]], ['name', 'day'], ['used']);
    }

    public static function prune(): int
    {
        return DB::table('daily_quotas')->where('day', '<', now('UTC')->subDays(self::KEEP_DAYS)->toDateString())->delete();
    }

    private static function row(string $name, string $day): Builder
    {
        return DB::table('daily_quotas')->where('name', $name)->where('day', $day);
    }
}
