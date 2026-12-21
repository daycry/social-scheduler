<?php

namespace App\Services\Studio\Bulk;

use App\Support\LocalDateTime;
use Carbon\CarbonImmutable;

/**
 * Fecha propuesta de cada fila, en la hora local de la marca: la de una columna, cada N días o en días fijos de la semana.
 * La cadencia cuenta por posición de la fila: una fila con problemas conserva su hueco en el calendario hasta que se corrige.
 */
final readonly class BulkSchedule
{
    /** Las fechas se guardan en columnas TIMESTAMP, que en MySQL terminan en enero de 2038. */
    public const LIMIT = '2038-01-01T00:00:00Z';

    /** @param array{mode: string, column?: string, start_date?: string, time?: string, every_days?: int, weekdays?: list<int>} $schedule */
    public function __construct(private array $schedule, private string $timezone) {}

    public function column(): ?string
    {
        return $this->schedule['mode'] === 'column' ? $this->schedule['column'] : null;
    }

    /** @return array{?CarbonImmutable, ?array{code: string, column: ?string, message: string}} instante en UTC o el problema */
    public function at(int $position, string $cell): array
    {
        if ($this->column() !== null) {
            if ($cell === '') {
                return [null, $this->problem('date_missing', 'Falta la fecha de publicación.')];
            }
            [$wall, $error] = LocalDateTime::parseTyped($cell, $this->timezone);
        } else {
            $wall = $this->day($position).'T'.$this->schedule['time'];
            $error = LocalDateTime::parseUnique($wall, $this->timezone) === null
                ? 'El '.CarbonImmutable::parse($wall)->format('d/m/Y').' las '.$this->schedule['time'].' no existen o se repiten por el cambio de hora. Elige otra hora.' : null;
        }

        return $error === null
            ? [LocalDateTime::parseUnique($wall, $this->timezone)->utc(), null]
            : [null, $this->problem('date_invalid', $error)];
    }

    private function day(int $position): string
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $this->schedule['start_date'], 'UTC');
        if ($this->schedule['mode'] === 'cadence') {
            return $day->addDays(($position - 1) * $this->schedule['every_days'])->format('Y-m-d');
        }
        $offsets = array_values(array_filter(range(0, 6), fn (int $offset) => in_array($day->addDays($offset)->isoWeekday(), $this->schedule['weekdays'], true)));
        $count = count($offsets);

        return $day->addDays(intdiv($position - 1, $count) * 7 + $offsets[($position - 1) % $count])->format('Y-m-d');
    }

    /** @return array{code: string, column: ?string, message: string} */
    private function problem(string $code, string $message): array
    {
        return ['code' => $code, 'column' => $this->column(), 'message' => $message];
    }
}
