<?php

namespace App\Services\Studio;

/** Alto de las filas de una tabla: cada una crece hasta su celda más larga. `board-objects.js` las dibuja con las mismas reglas. */
final class StudioTableLayout
{
    private const FONT_SIZE = 28;

    private const LINE_HEIGHT = 1.2;

    /** Alto de una línea de Fabric respecto al cuerpo. */
    private const TEXT_HEIGHT = 1.13;

    /** Las tablas se escriben en Arial, que no está en el catálogo: Inter ocupa casi lo mismo. */
    private const FONT = ['family' => 'Inter', 'style' => 'normal'];

    /** @return list<int> */
    public static function rowHeights(array $table, int|float $width): array
    {
        $size = $table['fontSize'] ?? self::FONT_SIZE;
        $padding = round($size * 0.4);
        $column = max(1, $width / count($table['rows'][0]) - $padding * 2);
        $heights = [];
        foreach ($table['rows'] as $index => $row) {
            $font = self::FONT + ['weight' => $index === 0 && self::hasHeader($table) ? 700 : 400];
            $lines = max(array_map(fn (string $cell): int => StudioTextFit::brokenLines($cell, $column, $font, $size), $row));
            $heights[] = (int) ceil($size * self::TEXT_HEIGHT * (($lines - 1) * self::LINE_HEIGHT + 1) + $padding * 2);
        }

        return $heights;
    }

    public static function hasHeader(array $table): bool
    {
        return $table['header'] ?? true;
    }
}
