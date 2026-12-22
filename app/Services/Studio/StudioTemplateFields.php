<?php

namespace App\Services\Studio;

use Illuminate\Validation\ValidationException;
use Normalizer;

/** Campos `{{nombre}}` de los textos y las celdas de una plantilla. Los nombres se comparan en NFC: una tilde puede venir junta o separada de su letra. */
final class StudioTemplateFields
{
    private const FIELD = '/\{\{ *([\p{L}_][\p{L}\p{M}\p{N}_]{0,63}) *\}\}/u';

    private const BRACES = '/\{\{[^{}\n]{0,80}\}{0,2}/u';

    private const MAX_TEXT = 10000;

    private const MAX_CELL = 500;

    private const MAX_BYTES = 2 * 1024 * 1024;

    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS;

    /** @return list<string> */
    public static function names(array $document): array
    {
        $names = [];
        self::mapTexts($document, function (string $text) use (&$names): string {
            $names += array_fill_keys(self::namesIn($text), true);

            return $text;
        });
        $names = array_keys($names);
        sort($names, SORT_STRING);

        return $names;
    }

    /** @return list<string> */
    public static function namesIn(string $text): array
    {
        preg_match_all(self::FIELD, $text, $matches);

        return array_map(self::name(...), $matches[1]);
    }

    public static function contains(string $text): bool
    {
        return preg_match(self::FIELD, $text) === 1;
    }

    /**
     * Llaves dobles que se quedarían tal cual en el diseño porque no forman un campo válido.
     *
     * @return list<string>
     */
    public static function unrecognized(array $document): array
    {
        $found = [];
        self::mapTexts($document, function (string $text) use (&$found): string {
            preg_match_all(self::BRACES, (string) preg_replace(self::FIELD, ' ', $text), $matches);
            $found += array_fill_keys($matches[0], true);

            return $text;
        });

        return array_keys($found);
    }

    /** @param array<string, string> $values */
    public static function substitute(array $document, array $values): array
    {
        $required = self::names($document);
        $provided = array_map(self::name(...), array_keys($values));
        if (count(array_unique($provided)) !== count($provided) || array_diff($required, $provided) !== [] || array_diff($provided, $required) !== []) {
            self::reject('Indica todos y solo los campos de la plantilla: '.implode(', ', $required).'.');
        }
        $values = array_combine($provided, $values);
        self::ensureExpansionFits($document, $values);

        return self::mapTexts($document, fn (string $text) => preg_replace_callback(self::FIELD, fn (array $match) => $values[self::name($match[1])], $text));
    }

    /**
     * Calcula el tamaño antes de reservar memoria: un campo repetido puede convertir una entrada pequeña en cientos de megabytes.
     *
     * @param  array<string, string>  $values
     */
    private static function ensureExpansionFits(array $document, array $values): void
    {
        $bytes = strlen(json_encode($document, self::JSON));
        $sizes = array_map(fn (string $value) => ['characters' => mb_strlen($value), 'bytes' => strlen(json_encode($value, self::JSON)) - 2], $values);
        self::mapTexts($document, function (string $text, int $limit) use ($sizes, &$bytes): string {
            $characters = mb_strlen($text);
            preg_match_all(self::FIELD, $text, $matches);
            foreach ($matches[0] as $index => $token) {
                $size = $sizes[self::name($matches[1][$index])];
                $characters += $size['characters'] - mb_strlen($token);
                $bytes += $size['bytes'] - strlen($token);
            }
            if ($matches[0] !== [] && $characters > $limit) {
                self::reject('La sustitución supera '.$limit.' caracteres en '.($limit === self::MAX_CELL ? 'una celda de tabla.' : 'un elemento de texto.'));
            }

            return $text;
        });
        if ($bytes > self::MAX_BYTES) {
            self::reject('La sustitución supera el límite de documento de 2 MiB.');
        }
    }

    /** @param callable(string, int): string $map recibe cada texto y su longitud máxima */
    private static function mapTexts(array $document, callable $map): array
    {
        $walk = function (array $elements) use (&$walk, $map): array {
            foreach ($elements as &$element) {
                if ($element['type'] === 'text') {
                    $element['text'] = $map($element['text'], self::MAX_TEXT);
                } elseif ($element['type'] === 'table') {
                    $element['table']['rows'] = array_map(fn (array $row) => array_map(fn (string $cell) => $map($cell, self::MAX_CELL), $row), $element['table']['rows']);
                } elseif ($element['type'] === 'group') {
                    $element['elements'] = $walk($element['elements']);
                }
            }

            return $elements;
        };
        foreach ($document['pages'] as &$page) {
            $page['elements'] = $walk($page['elements']);
        }

        return $document;
    }

    private static function name(int|string $name): string
    {
        return Normalizer::normalize((string) $name, Normalizer::FORM_C);
    }

    private static function reject(string $message): never
    {
        throw ValidationException::withMessages(['fields' => [$message]]);
    }
}
