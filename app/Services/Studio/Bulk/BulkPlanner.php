<?php

namespace App\Services\Studio\Bulk;

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Studio\StudioAssets;
use App\Services\Studio\StudioService;
use App\Services\Studio\StudioWatermark;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Resuelve el mapeo, los recursos y los destinos de un lote con un número fijo de consultas, tenga las filas que tenga. */
final class BulkPlanner
{
    private const MAX_EXPORT_PIXELS = 64_000_000;

    public function __construct(
        private readonly StudioAssets $assets,
        private readonly StudioService $studio,
        private readonly StudioWatermark $watermarks,
        private readonly BulkTargets $targets,
    ) {}

    /** Un diseño con línea de tiempo daría un vídeo por fila, y los lotes solo producen imágenes. */
    public static function ensureSupported(array $document): void
    {
        if ($document['schema_version'] !== 1) {
            throw ValidationException::withMessages(['design' => ['La creación en lote solo admite diseños sin línea de tiempo: este diseño es animado o de vídeo.']]);
        }
    }

    /**
     * @param  list<string>  $columns
     * @param  list<list<string>>  $rows  filas cuyas imágenes hay que resolver
     * @param  array{slots: list<array{slot: string, column: string}>, name_column: ?string}  $mapping
     * @param  ?array{targets: list<array>, text_column: ?string, schedule: ?array}  $publication
     * @param  ?array{format: ?string, quality: ?float, watermark: ?bool}  $export  con `watermark` nulo manda el kit de la marca
     */
    public function plan(User $user, Brand $brand, array $document, array $columns, array $rows, array $mapping, ?array $publication, ?array $export, string $name): BulkPlan
    {
        self::ensureSupported($document);
        $issues = [];
        $slots = $this->slots($document, $columns, $mapping, $issues);
        $pages = count($document['pages']);
        $targets = $publication === null ? [] : $this->targets->resolve($user, $brand, $publication['targets'], $pages);
        $format = $export['format'] ?? $this->targets->format($targets, $document);
        foreach ($targets as $index => $target) {
            foreach ($this->targets->errors($target, $pages, $document['width'], $document['height'], $format) as $message) {
                $issues[] = ['field' => 'publication.targets.'.$index, 'message' => $message];
            }
        }
        if (($export !== null || $publication !== null) && $document['width'] * $document['height'] * $pages > self::MAX_EXPORT_PIXELS) {
            $issues[] = ['field' => 'export', 'message' => 'El diseño es demasiado grande para exportar todas sus páginas a la vez (máximo 64 megapíxeles). Reduce su tamaño o sus páginas.'];
        }
        $watermark = $export === null ? null : $this->watermarks->snapshot($this->studio->kit($user, $brand)['watermark'], $format, $export['watermark']);
        $limit = (int) config('studio.watermark.max_pixels', 25_000_000);
        if ($watermark !== null && $limit < $document['width'] * $document['height']) {
            $issues[] = ['field' => 'watermark', 'message' => 'El diseño tiene '.ceil($document['width'] * $document['height'] / 1_000_000).' megapíxeles y la marca de agua solo se puede añadir hasta '.intdiv($limit, 1_000_000).'. Quítala de este lote o reduce el tamaño del diseño.'];
        }
        $schedule = isset($publication['schedule']) ? new BulkSchedule($publication['schedule'], $brand->timezone ?: 'UTC') : null;
        if ($schedule?->column() !== null) {
            $this->index($columns, $schedule->column(), 'publication.schedule.column');
        }
        [$byId, $byName] = $this->photos($user, $brand, $slots, $rows);

        return new BulkPlan($document, $columns, $slots, $targets, $format, $watermark !== null, $issues, $name,
            $this->index($columns, $mapping['name_column'] ?? null, 'mapping.name_column'), $this->index($columns, $publication['text_column'] ?? null, 'publication.text_column'),
            $schedule, $byId, $byName, $this->targets);
    }

    /** @param  list<array{field: string, message: string}>  $issues */
    private function slots(array $document, array $columns, array $mapping, array &$issues): array
    {
        $available = array_column(BulkSlots::of($document), null, 'key');
        $slots = [];
        foreach ($mapping['slots'] as $index => $entry) {
            $slot = $available[$entry['slot']] ?? throw ValidationException::withMessages(["mapping.slots.{$index}.slot" => ['El diseño no tiene el hueco «'.$entry['slot'].'». Vuelve a pedir sus huecos.']]);
            if (isset($slots[$slot['key']])) {
                throw ValidationException::withMessages(["mapping.slots.{$index}.slot" => ['El hueco «'.$slot['label'].'» está repetido.']]);
            }
            $slots[$slot['key']] = $slot + ['column' => $this->index($columns, $entry['column'], "mapping.slots.{$index}.column")];
        }
        foreach ($available as $key => $slot) {
            if ($slot['kind'] === 'field' && ! isset($slots[$key])) {
                $issues[] = ['field' => 'mapping.slots', 'message' => 'Elige una columna para el campo «'.$slot['label'].'»: sin ella el diseño mostraría {{'.$slot['label'].'}}.'];
            }
        }
        if ($slots === []) {
            $issues[] = ['field' => 'mapping.slots', 'message' => 'Elige al menos una columna: sin ninguna, todos los diseños serían iguales.'];
        }

        return array_values($slots);
    }

    private function index(array $columns, ?string $column, string $field): ?int
    {
        if ($column === null) {
            return null;
        }
        $index = array_search($column, $columns, true);

        return $index === false ? throw ValidationException::withMessages([$field => ["La tabla no tiene la columna «{$column}»."]]) : $index;
    }

    /** @return array{array<string, array>, array<string, list<array>>} imágenes listas de la marca por UUID y por nombre, solo las que cita la tabla */
    private function photos(User $user, Brand $brand, array $slots, array $rows): array
    {
        $this->assets->assertBrand($user, $brand);
        $wanted = [];
        foreach ($slots as $slot) {
            if ($slot['kind'] === 'image') {
                foreach ($rows as $row) {
                    $wanted[mb_strtolower($row[$slot['column']])] = true;
                }
            }
        }
        unset($wanted['']);
        $byId = $byName = [];
        if ($wanted === []) {
            return [$byId, $byName];
        }
        // Se compara en PHP: SQLite no pasa a minúsculas las tildes y MySQL además las ignoraría.
        $photos = DB::table('studio_assets')->join('media_assets', 'media_assets.id', '=', 'studio_assets.media_asset_id')
            ->where('studio_assets.user_id', $user->id)->where('studio_assets.brand_id', $brand->id)->where('media_assets.user_id', $user->id)
            ->where('media_assets.kind', MediaAsset::KIND_IMAGE)->where('media_assets.status', MediaAsset::STATUS_READY)
            ->where('media_assets.width', '>', 0)->where('media_assets.height', '>', 0)->orderBy('media_assets.id')
            ->select(['media_assets.uuid', 'media_assets.original_name', 'media_assets.width', 'media_assets.height'])->cursor();
        foreach ($photos as $row) {
            $photo = ['id' => $row->uuid, 'width' => (int) $row->width, 'height' => (int) $row->height];
            if (isset($wanted[$row->uuid])) {
                $byId[$row->uuid] = $photo;
            }
            $name = mb_strtolower(trim(BulkTable::composed($row->original_name)));
            if (isset($wanted[$name])) {
                $byName[$name][] = $photo;
            }
        }

        return [$byId, $byName];
    }
}
