<?php

namespace App\Services\Studio\Bulk;

use App\Services\Studio\StudioDocument;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Reglas de un lote ya resueltas (huecos, recursos, destinos y fechas). La revisión, la creación, el proceso y el reintento
 * comprueban cada fila con este mismo plan. Lo construye `BulkPlanner`.
 */
final readonly class BulkPlan
{
    /** @var array<string, array> elementos del diseño por id */
    private array $elements;

    /**
     * @param  list<string>  $columns
     * @param  list<array{key: string, kind: string, label: string, column: int}>  $slots  huecos con columna y su índice
     * @param  array<string, array{id: string, width: int, height: int}>  $photosById
     * @param  array<string, list<array{id: string, width: int, height: int}>>  $photosByName
     * @param  list<array<string, mixed>>  $targets
     * @param  list<array{field: string, message: string}>  $issues  lo que impide crear el lote entero
     */
    public function __construct(
        public array $document,
        public array $columns,
        public array $slots,
        public array $targets,
        public string $format,
        public bool $watermark,
        public array $issues,
        private string $name,
        private ?int $nameColumn,
        private ?int $textColumn,
        private ?BulkSchedule $schedule,
        private array $photosById,
        private array $photosByName,
        private BulkTargets $rules,
    ) {
        $this->elements = BulkDocument::elements($document);
    }

    /**
     * @param  list<string>  $values  celdas en el orden de las columnas
     * @param  ?CarbonImmutable  $date  fecha ya fijada para una fila con cadencia; sin ella se calcula
     */
    public function row(int $position, array $values, ?CarbonImmutable $date = null): BulkRow
    {
        $problems = [];
        $content = [];
        foreach ($this->slots as $slot) {
            $column = $this->columns[$slot['column']];
            $value = $values[$slot['column']];
            if ($value === '') {
                $problems[$slot['column'].'empty'] = ['code' => 'empty_value', 'column' => $column, 'message' => "La columna «{$column}» está vacía."];
            } elseif ($slot['kind'] !== 'image') {
                $content[$slot['key']] = $value;
            } elseif (is_array($photo = $this->photo($value))) {
                $scale = BulkDocument::scale($this->elements[substr($slot['key'], strlen('image:'))], $photo);
                if ($scale >= BulkDocument::MIN_SCALE && $scale <= BulkDocument::MAX_SCALE) {
                    $content[$slot['key']] = $photo;
                } else {
                    [$size, $fix] = $scale < BulkDocument::MIN_SCALE ? ['grande', 'pequeña'] : ['pequeña', 'grande'];
                    $problems[$slot['column'].'scale'] = ['code' => 'image_scale', 'column' => $column, 'message' => "La imagen «{$value}» es demasiado {$size} para su hueco (más de 100 veces). Usa una más {$fix}."];
                }
            } else {
                $problems[$slot['column'].'image'] = ['code' => $photo === 0 ? 'image_missing' : 'image_ambiguous', 'column' => $column, 'message' => $photo === 0
                    ? "No hay ninguna imagen «{$value}» en los recursos de la marca."
                    : "Hay {$photo} imágenes llamadas «{$value}» en los recursos de la marca: elige una."];
            }
        }
        if ($problems === []) {
            try {
                BulkDocument::apply($this->document, $content);
            } catch (ValidationException $e) {
                $problems[] = ['code' => 'text_too_long', 'column' => null, 'message' => $e->getMessage()];
            }
        }
        $text = $this->text($values);
        foreach ($this->targets as $target) {
            foreach ($target['type'] === null ? [] : $this->rules->textErrors($target, $text) as $message) {
                $problems[] = ['code' => 'network_text', 'column' => $this->columns[$this->textColumn], 'message' => $message];
            }
        }
        $scheduledAt = null;
        if ($this->schedule !== null) {
            $dateColumn = $this->schedule->column();
            [$scheduledAt, $problem] = $dateColumn === null && $date !== null
                ? [$date, null]
                : $this->schedule->at($position, $dateColumn === null ? '' : $values[array_search($dateColumn, $this->columns, true)]);
            if ($problem !== null) {
                $problems[] = $problem;
            } elseif ($scheduledAt->gte(BulkSchedule::LIMIT)) {
                $problems[] = ['code' => 'date_too_far', 'column' => $dateColumn, 'message' => 'La fecha de publicación debe ser anterior a '.substr(BulkSchedule::LIMIT, 0, 4).'.'];
                $scheduledAt = null;
            } elseif ($scheduledAt->lte(now())) {
                $problems[] = ['code' => 'date_past', 'column' => $dateColumn, 'message' => 'La fecha de publicación ya ha pasado.'];
            }
        }
        $name = $this->nameColumn === null ? '' : mb_substr(trim(StudioDocument::cleanName(str_replace("\n", ' ', $values[$this->nameColumn]))), 0, 255);

        return new BulkRow($position, $name !== '' ? $name : mb_substr($this->name, 0, 240).' · '.$position, $scheduledAt, $content, array_values($problems));
    }

    /** Texto de la publicación de esta fila. */
    public function text(array $values): string
    {
        return $this->textColumn === null ? '' : $values[$this->textColumn];
    }

    public function document(BulkRow $row): array
    {
        return BulkDocument::apply($this->document, $row->content);
    }

    /** ¿Cambia el diseño entre estas dos versiones de la fila? Corregir el texto o la fecha de la publicación no lo toca. */
    public function changesDesign(array $before, array $after): bool
    {
        foreach ([...array_column($this->slots, 'column'), ...($this->nameColumn === null ? [] : [$this->nameColumn])] as $column) {
            if ($before[$column] !== $after[$column]) {
                return true;
            }
        }

        return false;
    }

    public function dateColumn(): ?string
    {
        return $this->schedule?->column();
    }

    /** @return array{id: string, width: int, height: int}|int la imagen o cuántas coinciden */
    private function photo(string $value): array|int
    {
        $byId = $this->photosById[mb_strtolower($value)] ?? null;
        if ($byId !== null) {
            return $byId;
        }
        $named = $this->photosByName[mb_strtolower($value)] ?? [];

        return count($named) === 1 ? $named[0] : count($named);
    }
}
