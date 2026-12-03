<?php

namespace App\Services\Studio;

class StudioFontLibrary
{
    private static function catalog(): array
    {
        static $catalog;

        return $catalog ??= array_change_key_case(array_column(
            json_decode(file_get_contents(resource_path('js/Studio/font-library.json')), true, flags: JSON_THROW_ON_ERROR),
            null,
            'family',
        ));
    }

    public static function find(string $family): ?array
    {
        return self::catalog()[strtolower(trim($family))] ?? null;
    }

    public static function supportsWeight(string $family, int $weight): bool
    {
        $weights = self::find($family)['weights'] ?? [];

        return $weights !== [] && $weight >= $weights[0] && $weight <= $weights[array_key_last($weights)];
    }

    public function description(): string
    {
        $faces = array_map(fn (array $font): string => $font['family'].' ('.implode('–', $font['weights']).')', self::catalog());

        return ' Familias disponibles sin subir archivos: Arial, '.implode(', ', $faces).'. Sin font_id se elige, por orden, la cara privada activa del peso exacto, la biblioteca si cubre ese peso y la cara privada de peso más cercano (en empate, la más pesada). Si hace falta, se aplica negrita sintética.';
    }
}
