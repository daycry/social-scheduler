<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Exception;
use ValueError;

/** Convierte una fecha local al minuto solo si representa un único instante real. */
final class LocalDateTime
{
    public static function parseUnique(string $wall, string $timezone): ?CarbonImmutable
    {
        try {
            $naive = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $wall, 'UTC');
            $zone = new DateTimeZone($timezone);
        } catch (Exception|ValueError) {
            return null;
        }
        if (! $naive || $naive->format('Y-m-d\TH:i') !== $wall) {
            return null;
        }

        $offsets = [$zone->getOffset($naive)];
        foreach ($zone->getTransitions($naive->getTimestamp() - 86400, $naive->getTimestamp() + 86400) ?: [] as $transition) {
            $offsets[] = $transition['offset'];
        }
        $valid = [];
        foreach (array_unique($offsets) as $offset) {
            $at = $naive->subSeconds($offset)->setTimezone($zone);
            if ($at->format('Y-m-d\TH:i') === $wall) {
                $valid[] = $at;
            }
        }

        return count($valid) === 1 ? $valid[0] : null;
    }

    /**
     * Fecha escrita por una persona en una tabla (AAAA-MM-DD HH:MM o DD/MM/AAAA HH:MM), en la hora local de `$timezone`.
     *
     * @return array{?string, ?string} la hora local `Y-m-d\TH:i` o, si no vale, el motivo
     */
    public static function parseTyped(string $value, string $timezone): array
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{1,2}):(\d{2})(?::(\d{2}))?$/D', $value, $m) === 1) {
            [$year, $month, $day] = [$m[1], $m[2], $m[3]];
        } elseif (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4}) (\d{1,2}):(\d{2})(?::(\d{2}))?$/D', $value, $m) === 1) {
            [$day, $month, $year] = [$m[1], $m[2], $m[3]];
            if ((int) $month > 12) {
                return [null, "La fecha «{$value}» tiene el mes {$month}: con barras el formato es DD/MM/AAAA (primero el día, después el mes)."];
            }
        } else {
            return [null, "La fecha «{$value}» no tiene un formato válido: usa AAAA-MM-DD HH:MM o DD/MM/AAAA HH:MM."];
        }
        [$hour, $minute, $second] = [(int) $m[4], (int) $m[5], (int) ($m[6] ?? 0)];
        if (! checkdate((int) $month, (int) $day, (int) $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return [null, "La fecha «{$value}» no existe en el calendario."];
        }
        if ($second !== 0) {
            return [null, "La fecha «{$value}» lleva segundos distintos de 00: las publicaciones se programan al minuto."];
        }

        $wall = sprintf('%04d-%02d-%02dT%02d:%02d', $year, $month, $day, $hour, $minute);

        return self::parseUnique($wall, $timezone) === null
            ? [null, "La hora «{$value}» no existe o es ambigua en la zona horaria de la marca (cambio de hora)."]
            : [$wall, null];
    }
}
