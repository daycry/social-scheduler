<?php

namespace App\Services\Studio;

/** Ajuste del cuerpo al cambiar de fuente. text-fit.js calcula lo mismo con las mismas medidas. */
final class StudioTextFit
{
    private const USABLE_WIDTH = 0.98;

    private const MINIMUM_RATIO = 0.6;

    private const ROUNDING = 0.001;

    /** Alto de una línea respecto al cuerpo, el de Fabric (`_fontSizeMult`). */
    private const LINE = 1.13;

    /**
     * Mayor cuerpo con el que la fuente nueva ocupa las mismas líneas que la original, o null si no cabe ni en el mínimo.
     *
     * @param  array{family: string, weight: int, style: string}  $original
     * @param  array{family: string, weight: int, style: string}  $replacement
     */
    public static function size(string $text, int|float $width, array $original, array $replacement, int|float $size, int|float $charSpacing = 0): int|float|null
    {
        // El editor ensancha la caja hasta la palabra más larga: ese es el sitio que ya ocupaba el texto.
        $width = max($width, self::longest($text, $original, $size, $charSpacing));
        $lines = self::lines($text, $width, $original, $size, $charSpacing);
        $step = max(1, (int) floor($size / 60));
        for ($candidate = $size; $candidate >= $size * self::MINIMUM_RATIO; $candidate -= $step) {
            if (self::lines($text, $width, $replacement, $candidate, $charSpacing) <= $lines) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Mayor cuerpo, sin pasar del actual, con el que el texto cabe en un hueco, y si cabe. Si ni en el mínimo cabe, devuelve el mínimo.
     *
     * @param  array{family: string, weight: int, style: string}  $font
     * @return array{int|float, bool}
     */
    public static function within(string $text, int|float $width, int|float $height, array $font, int|float $size, int|float $lineHeight, int|float $charSpacing = 0): array
    {
        $fits = fn (int|float $candidate): bool => self::height(self::lines($text, $width, $font, $candidate, $charSpacing), $candidate, $lineHeight) <= $height + self::ROUNDING;
        if ($fits($size)) {
            return [$size, true];
        }
        $step = max(1, (int) floor($size / 60));
        // Cuanto menor es el cuerpo menos ocupa, así que basta una búsqueda binaria entre los pasos.
        $small = (int) floor(($size - $size * self::MINIMUM_RATIO) / $step + self::ROUNDING);
        if (! $fits($size - $small * $step)) {
            return [$size - $small * $step, false];
        }
        $large = 0;
        while ($small - $large > 1) {
            $middle = intdiv($small + $large, 2);
            $fits($size - $middle * $step) ? $small = $middle : $large = $middle;
        }

        return [$size - $small * $step, true];
    }

    /** Alto que ocupan esas líneas al dibujarse. */
    public static function height(int|float $lines, int|float $size, int|float $lineHeight): float
    {
        return $size * self::LINE * (($lines - 1) * $lineHeight + 1);
    }

    /** Ancho de caja que necesita la palabra más larga. */
    public static function longest(string $text, array $font, int|float $size, int|float $charSpacing = 0): float
    {
        $widths = self::widths($font);

        return (max(array_map(fn (string $word) => self::advance($word, $widths, $charSpacing), preg_split('/[ \n]/', $text))) - $charSpacing) * $size / 1000 / self::USABLE_WIDTH;
    }

    /** Líneas que ocupa el texto con los saltos automáticos incluidos, o INF si una palabra no cabe en la caja. */
    public static function lines(string $text, int|float $width, array $font, int|float $size, int|float $charSpacing = 0): int|float
    {
        $widths = self::widths($font);
        // La última letra de la línea no lleva espaciado.
        $limit = $width * self::USABLE_WIDTH * 1000 / $size + self::ROUNDING + $charSpacing;
        $measure = fn (string $word): int|float => self::advance($word, $widths, $charSpacing);
        $space = $measure(' ');
        $lines = 0;
        foreach (explode("\n", $text) as $paragraph) {
            $used = 0;
            $lines++;
            foreach (explode(' ', $paragraph) as $word) {
                $length = $measure($word);
                if ($length > $limit) {
                    return INF;
                }
                if ($used > 0 && $used + $space + $length > $limit) {
                    $lines++;
                    $used = $length;
                } else {
                    $used += ($used > 0 ? $space : 0) + $length;
                }
            }
        }

        return $lines;
    }

    /** Líneas que ocupa un texto que puede partirse en cualquier letra, como el de una celda. */
    public static function brokenLines(string $text, int|float $width, array $font, int|float $size): int
    {
        $widths = self::widths($font);

        return array_sum(array_map(fn (string $paragraph): int => max(1, (int) ceil(self::advance($paragraph, $widths, 0) * $size / 1000 / $width)), explode("\n", $text)));
    }

    private static function advance(string $word, array $widths, int|float $charSpacing): int|float
    {
        return array_sum(array_map(fn (string $char) => ($widths[$char] ?? self::estimate($char)) + $charSpacing, mb_str_split($word)));
    }

    /** @return array<string, int> */
    private static function widths(array $font): array
    {
        static $metrics, $cache = [];
        $metrics ??= json_decode(file_get_contents(resource_path('js/Studio/font-metrics.json')), true, flags: JSON_THROW_ON_ERROR);
        $family = StudioFontLibrary::find($font['family'])['family'] ?? null;
        $styles = $metrics['families'][$family] ?? null;
        if ($styles === null) {
            return [];
        }
        $style = isset($styles[$font['style']]) ? $font['style'] : 'normal';
        $weights = array_keys($styles[$style]);
        $weight = array_find($weights, fn (int $candidate) => $candidate >= $font['weight']) ?? $weights[array_key_last($weights)];

        return $cache[$family][$style][$weight] ??= array_combine(mb_str_split($metrics['chars']), $styles[$style][$weight]);
    }

    /** Avances prudentes para una fuente propia de la marca, cuyo archivo no se mide. */
    private static function estimate(string $char): int
    {
        return match (true) {
            preg_match('/[MWm@%]/', $char) === 1 => 1320,
            preg_match("/[ilIjtf.,:! '′]/u", $char) === 1 => 552,
            preg_match('/[abdeghknopquvxyz]/', $char) === 1 => 876,
            $char === 'r' => 684,
            default => 972,
        };
    }
}
