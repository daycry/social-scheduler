<?php

namespace App\Services\Studio\Bulk;

use App\Services\Studio\StudioTemplateFields;

/** Aplica al documento los valores de una fila. No valida ni consulta la base de datos. */
final class BulkDocument
{
    /**
     * @param  array<string, string|array{id: string, width: int, height: int}>  $values  contenido por clave de hueco
     */
    public static function apply(array $document, array $values): array
    {
        $fields = [];
        foreach ($values as $key => $value) {
            if (str_starts_with($key, 'field:')) {
                $fields[substr($key, 6)] = $value;
            }
        }
        // Los campos van primero: un texto de la tabla que contenga «{{algo}}» es contenido, no un campo.
        $document = StudioTemplateFields::substitute($document, $fields);
        $walk = function (array $elements) use (&$walk, $values): array {
            foreach ($elements as &$element) {
                if ($element['type'] === 'group') {
                    $element['elements'] = $walk($element['elements']);
                } elseif ($element['type'] === 'text' && isset($values['text:'.$element['id']])) {
                    $element['text'] = $values['text:'.$element['id']];
                } elseif ($element['type'] === 'image' && isset($values['image:'.$element['id']])) {
                    $element = self::cover($element, $values['image:'.$element['id']]);
                }
            }

            return $elements;
        };
        foreach ($document['pages'] as &$page) {
            $page['elements'] = $walk($page['elements']);
        }

        return $document;
    }

    /**
     * La foto nueva llena el hueco sin deformarse, centrada y recortada: el mismo cálculo que «Reemplazar foto» del editor
     * (`coverPhoto` de resources/js/Studio/photo-cover.js); los dos comparten los casos de tests/Fixtures/studio/photo-cover.json.
     *
     * @param  array{id: string, width: int, height: int}  $photo
     */
    public static function cover(array $element, array $photo): array
    {
        $frameWidth = $element['width'] * ($element['scaleX'] ?? 1);
        $frameHeight = $element['height'] * ($element['scaleY'] ?? 1);
        $scale = max($frameWidth / $photo['width'], $frameHeight / $photo['height']);
        $width = $frameWidth / $scale;
        $height = $frameHeight / $scale;
        unset($element['template_photo']);

        return array_replace($element, ['asset_id' => $photo['id'], 'width' => $width, 'height' => $height,
            'cropX' => max(0, ($photo['width'] - $width) / 2), 'cropY' => max(0, ($photo['height'] - $height) / 2),
            'scaleX' => $scale, 'scaleY' => $scale]);
    }
}
