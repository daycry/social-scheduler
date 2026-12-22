<?php

namespace App\Services\Studio\Bulk;

use App\Services\Studio\StudioTemplateFields;
use Illuminate\Support\Str;

/** Huecos de un diseño que una tabla puede rellenar: los campos `{{nombre}}`, los textos sin campos y las imágenes. */
final class BulkSlots
{
    /**
     * Las capas bloqueadas u ocultas no son huecos; un campo sí lo es esté donde esté, porque sin valor se vería la llave en el diseño.
     *
     * @return list<array{key: string, kind: 'field'|'text'|'image', label: string, page: int, sample: ?string}>
     */
    public static function of(array $document): array
    {
        $slots = array_map(fn (string $name) => ['key' => 'field:'.$name, 'kind' => 'field', 'label' => $name, 'page' => self::fieldPage($document, $name), 'sample' => null], StudioTemplateFields::names($document));
        foreach ($document['pages'] as $index => $page) {
            $images = 0;
            $walk = function (array $elements) use (&$walk, &$slots, &$images, $index): void {
                foreach ($elements as $element) {
                    if (($element['locked'] ?? false) || ! ($element['visible'] ?? true) || $element['width'] <= 0 || $element['height'] <= 0) {
                        continue;
                    }
                    $name = trim($element['name'] ?? '');
                    if ($element['type'] === 'group') {
                        $walk($element['elements']);
                    } elseif ($element['type'] === 'image') {
                        $images++;
                        $slots[] = ['key' => 'image:'.$element['id'], 'kind' => 'image', 'label' => $name !== '' ? $name : 'Imagen '.$images, 'page' => $index + 1, 'sample' => $element['asset_id'] ?? null];
                    } elseif ($element['type'] === 'text' && ! StudioTemplateFields::contains($element['text'])) {
                        $slots[] = ['key' => 'text:'.$element['id'], 'kind' => 'text', 'label' => self::textLabel($element), 'page' => $index + 1, 'sample' => Str::limit(Str::squish($element['text']), 80, '…')];
                    }
                }
            };
            $walk($page['elements']);
        }

        return $slots;
    }

    /**
     * Mapeo propuesto por nombre, sin distinguir mayúsculas, tildes ni guiones. Una capa solo se propone si su nombre es único: con tres
     * capas llamadas «Texto» no se sabe cuál es la de la columna.
     *
     * @param  list<array{key: string, kind: string, label: string}>  $slots
     * @param  list<string>  $columns
     * @return array{slots: list<array{slot: string, column: string}>, name_column: ?string}
     */
    public static function propose(array $slots, array $columns): array
    {
        $byName = [];
        foreach ($columns as $column) {
            $byName[self::plain($column)] ??= $column;
        }
        $layers = array_count_values(array_map(fn (array $slot) => self::plain($slot['label']), array_filter($slots, fn (array $slot) => $slot['kind'] !== 'field')));
        $mapped = [];
        foreach ($slots as $slot) {
            $name = self::plain($slot['label']);
            if (isset($byName[$name]) && ($slot['kind'] === 'field' || $layers[$name] === 1)) {
                $mapped[] = ['slot' => $slot['key'], 'column' => $byName[$name]];
            }
        }

        return ['slots' => $mapped, 'name_column' => $byName['nombre'] ?? $byName['nombre del diseno'] ?? null];
    }

    /** Nombre de una capa de texto: el suyo o cómo empieza lo que dice. */
    public static function textLabel(array $element): string
    {
        return trim($element['name'] ?? '') ?: (Str::limit(Str::squish($element['text']), 40, '…') ?: 'Texto');
    }

    private static function plain(string $name): string
    {
        return trim((string) preg_replace('/[\s_\-]+/', ' ', Str::lower(Str::ascii($name))));
    }

    private static function fieldPage(array $document, string $name): int
    {
        foreach ($document['pages'] as $index => $page) {
            if (in_array($name, StudioTemplateFields::names(['pages' => [$page]] + $document), true)) {
                return $index + 1;
            }
        }

        return 1;
    }
}
