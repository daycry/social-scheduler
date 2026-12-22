<?php

namespace App\Services\Studio\Bulk;

use App\Models\Studio\StudioDataset;
use App\Models\User;
use App\Services\Studio\StudioDatasets;
use App\Support\PublicId;
use Illuminate\Validation\ValidationException;
use Normalizer;

/** La tabla de un lote: nombres de columna únicos y filas de texto en ese mismo orden. Las filas en blanco no cuentan. */
final readonly class BulkTable
{
    public const MAX_COLUMNS = 30;

    public const MAX_CELL = 10000;

    /**
     * @param  list<string>  $columns
     * @param  list<list<string>>  $rows
     */
    private function __construct(public array $columns, public array $rows) {}

    /** @param array{dataset_id?: string, revision?: int, columns?: array, rows?: array} $source */
    public static function from(User $user, int $brandId, array $source): self
    {
        if (! isset($source['dataset_id'])) {
            return self::inline($source['columns'] ?? [], $source['rows'] ?? []);
        }
        $dataset = PublicId::query(StudioDataset::ownedBy($user)->where('brand_id', $brandId), $source['dataset_id'], 'source.dataset_id')->firstOrFail();
        if ($dataset->row_count > self::maxRows()) {
            self::tooManyRows($dataset->row_count);
        }
        $table = app(StudioDatasets::class)->read($user->id, $brandId, $dataset, $source['revision'] ?? null);

        return self::inline(array_column($table['columns'], 'label'), array_column($table['rows'], 'values'));
    }

    public static function inline(array $columns, array $rows): self
    {
        $columns = array_map(fn (mixed $name, int $index) => self::column($name, $index + 1), array_values($columns), array_keys(array_values($columns)));
        if ($columns === [] || count($columns) > self::MAX_COLUMNS) {
            self::reject('La tabla debe tener entre 1 y '.self::MAX_COLUMNS.' columnas; tiene '.count($columns).'.');
        }
        $repeated = array_keys(array_filter(array_count_values(array_map(mb_strtolower(...), $columns)), fn (int $times) => $times > 1));
        if ($repeated !== []) {
            self::reject('Hay columnas con el mismo nombre: «'.implode('», «', $repeated).'». Cambia el nombre de una.');
        }
        $clean = [];
        foreach (array_values($rows) as $index => $row) {
            if (! is_array($row)) {
                self::reject('La fila '.($index + 1).' debe ser una lista de celdas.');
            }
            $cells = array_map(fn (mixed $cell) => self::cell($cell, $index + 1), array_values($row));
            if (count($cells) > count($columns) && implode('', array_slice($cells, count($columns))) !== '') {
                self::reject('La fila '.($index + 1).' tiene más celdas que columnas hay en la tabla.');
            }
            $cells = array_pad(array_slice($cells, 0, count($columns)), count($columns), '');
            if (implode('', $cells) !== '') {
                $clean[] = $cells;
            }
        }
        if ($clean === []) {
            self::reject('La tabla no tiene filas con datos.');
        }
        if (count($clean) > self::maxRows()) {
            self::tooManyRows(count($clean));
        }

        return new self($columns, $clean);
    }

    /** Corrige celdas de una fila por nombre de columna. */
    public static function correct(array $columns, array $values, array $changes): array
    {
        foreach ($changes as $change) {
            $index = array_search($change['column'], $columns, true);
            if ($index === false) {
                self::reject('La columna «'.$change['column'].'» no existe en este lote.', 'items');
            }
            $values[$index] = self::cell($change['value'], null);
        }

        return $values;
    }

    public static function maxRows(): int
    {
        return (int) config('studio.bulk.max_rows', 100);
    }

    /** Las tildes, siempre unidas a su letra: macOS las guarda separadas en los nombres de archivo y un mismo nombre no coincidiría. */
    public static function composed(string $text): string
    {
        return Normalizer::normalize($text, Normalizer::FORM_C) ?: $text;
    }

    private static function column(mixed $name, int $number): string
    {
        $name = is_scalar($name) ? trim((string) preg_replace('/\s+/u', ' ', (string) $name)) : '';
        if ($name === '') {
            self::reject("La columna {$number} no tiene nombre: escribe uno en la primera fila.");
        }
        if (mb_strlen($name) > 255) {
            self::reject("El nombre de la columna {$number} supera los 255 caracteres.");
        }

        return $name;
    }

    private static function cell(mixed $cell, ?int $row): string
    {
        if ($cell !== null && ! is_string($cell) && ! is_int($cell) && ! is_float($cell)) {
            self::reject(($row === null ? 'La corrección' : 'La fila '.$row).' contiene una celda que no es texto ni número.', $row === null ? 'items' : 'source');
        }
        $text = trim(str_replace(["\r\n", "\r"], "\n", self::composed((string) $cell)));
        if (mb_strlen($text) > self::MAX_CELL) {
            self::reject(($row === null ? 'La corrección' : 'La fila '.$row).' contiene una celda de más de '.self::MAX_CELL.' caracteres.', $row === null ? 'items' : 'source');
        }

        return $text;
    }

    private static function tooManyRows(int $rows): never
    {
        self::reject('Un lote admite hasta '.self::maxRows().' filas; la tabla tiene '.$rows.'. Divídela en varios lotes.');
    }

    private static function reject(string $message, string $field = 'source'): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
