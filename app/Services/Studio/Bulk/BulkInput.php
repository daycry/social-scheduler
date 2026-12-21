<?php

namespace App\Services\Studio\Bulk;

use App\Services\Studio\StudioWatermark;
use App\Support\PublicId;
use Illuminate\Validation\Rule;

/** Forma de las peticiones de un lote: las mismas reglas para la web, la API y el MCP. Las celdas las comprueba `BulkTable`. */
final class BulkInput
{
    /** @return array<string, list<mixed>> */
    public static function previewRules(): array
    {
        return self::rules(['sometimes']);
    }

    /** @return array<string, list<mixed>> */
    public static function createRules(): array
    {
        return ['request_key' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9._:\-]+$/D']] + self::rules(['required']);
    }

    /** @return array<string, list<mixed>> */
    public static function retryRules(): array
    {
        return [
            'items' => ['sometimes', 'array', 'list', 'min:1', 'max:'.BulkTable::maxRows()],
            'items.*' => ['array:id,values,scheduled_at'],
            'items.*.id' => ['required', PublicId::FORMAT, 'distinct'],
            'items.*.values' => ['sometimes', 'array', 'list', 'max:'.BulkTable::MAX_COLUMNS],
            'items.*.values.*' => ['array:column,value'],
            'items.*.values.*.column' => ['required', 'string', 'max:255'],
            'items.*.values.*.value' => ['nullable', 'string', 'max:'.BulkTable::MAX_CELL],
            'items.*.scheduled_at' => ['sometimes', 'required', 'date_format:Y-m-d\TH:i'],
        ];
    }

    /** @return array{slots: list<array{slot: string, column: string}>, name_column: ?string} */
    public static function mapping(array $mapping): array
    {
        return ['slots' => array_map(fn (array $entry) => ['slot' => $entry['slot'], 'column' => $entry['column']], array_values($mapping['slots'] ?? [])), 'name_column' => $mapping['name_column'] ?? null];
    }

    /** @return ?array{targets: list<array>, text_column: ?string, schedule: ?array} */
    public static function publication(?array $publication): ?array
    {
        return $publication === null ? null : ['targets' => array_values($publication['targets']), 'text_column' => $publication['text_column'] ?? null, 'schedule' => $publication['schedule'] ?? null];
    }

    /**
     * Opciones de exportación, o null si el lote solo crea diseños. Un borrador siempre necesita su imagen.
     *
     * @return ?array{format: ?string, quality: ?float, watermark: ?bool}
     */
    public static function export(array $data): ?array
    {
        return ($data['export'] ?? true) || isset($data['publication'])
            ? ['format' => $data['format'] ?? null, 'quality' => isset($data['quality']) ? (float) $data['quality'] : null, 'watermark' => isset($data['watermark']) ? (bool) $data['watermark'] : null] : null;
    }

    private static function rules(array $presence): array
    {
        return [
            'revision' => ['sometimes', 'integer', 'min:1'],
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source' => [...$presence, 'array:dataset_id,revision,columns,rows'],
            'source.dataset_id' => ['exclude_without:source', 'required_without:source.columns', 'missing_with:source.columns', PublicId::FORMAT],
            'source.revision' => ['sometimes', 'integer', 'min:1'],
            'source.columns' => ['exclude_without:source', 'required_without:source.dataset_id', 'array'],
            'source.rows' => ['exclude_without:source', 'required_with:source.columns', 'array'],
            'mapping' => [...$presence, 'array:slots,name_column'],
            'mapping.slots' => ['required_with:mapping', 'array', 'list', 'max:500'],
            'mapping.slots.*' => ['array:slot,column'],
            'mapping.slots.*.slot' => ['required', 'string', 'max:80'],
            'mapping.slots.*.column' => ['required', 'string', 'max:255'],
            'mapping.name_column' => ['nullable', 'string', 'max:255'],
            'publication' => ['sometimes', 'nullable', 'array:targets,text_column,schedule'],
            'publication.targets' => ['required_with:publication', 'array', 'list', 'min:1', 'max:20'],
            'publication.targets.*' => ['array:account_id,content_type,options'],
            'publication.targets.*.account_id' => ['required', PublicId::FORMAT, 'distinct'],
            'publication.targets.*.content_type' => ['sometimes', 'nullable', 'string', 'max:40'],
            'publication.targets.*.options' => ['sometimes', 'nullable', 'array:pinterest_board_id'],
            'publication.targets.*.options.pinterest_board_id' => ['sometimes', 'string', 'max:30'],
            'publication.text_column' => ['nullable', 'string', 'max:255'],
            'publication.schedule' => ['nullable', 'array:mode,column,start_date,time,every_days,weekdays'],
            'publication.schedule.mode' => ['required_with:publication.schedule', Rule::in(['column', 'cadence', 'weekdays'])],
            'publication.schedule.column' => ['required_if:publication.schedule.mode,column', 'string', 'max:255'],
            'publication.schedule.start_date' => ['required_if:publication.schedule.mode,cadence,weekdays', 'date_format:Y-m-d'],
            'publication.schedule.time' => ['required_if:publication.schedule.mode,cadence,weekdays', 'date_format:H:i'],
            'publication.schedule.every_days' => ['required_if:publication.schedule.mode,cadence', 'integer', 'between:1,365'],
            'publication.schedule.weekdays' => ['required_if:publication.schedule.mode,weekdays', 'array', 'list', 'min:1', 'max:7'],
            'publication.schedule.weekdays.*' => ['integer', 'between:1,7', 'distinct'],
            'export' => ['sometimes', 'boolean'],
            'format' => ['sometimes', 'nullable', Rule::in(StudioWatermark::FORMATS)],
            'quality' => ['sometimes', 'nullable', 'numeric', 'between:0.1,1'],
            'watermark' => ['sometimes', 'nullable', 'boolean'],
        ];
    }
}
