<?php

namespace App\Services\Studio;

/** Palette roles for the system catalog. The editor uses the same rules in palette.js. */
final class StudioTemplatePalette
{
    /** Contraste que se pide al elegir el color de un texto. */
    public const TEXT_MINIMUM = 4.5;

    /** Por debajo de este contraste un texto ya no se lee. */
    public const TEXT_LEGIBLE = 3.0;

    private const DARK_LUMINANCE = 0.1;

    /** Blanco y negro en la forma de `key`. */
    public const COMMON = ['#ffffffff', '#000000ff'];

    /** @return array{ink: string, accent: string, paper: string, pop: string, card: string, block: string} */
    public static function resolve(array $defaults, array $colors, ?string $darkPaper = null): array
    {
        [$defaultInk, $defaultAccent, $defaultPaper, $defaultPop] = $defaults;
        $entries = [];
        foreach ($colors as $color) {
            if (StudioDocument::color($color)) {
                $solid = self::opaque($color);
                $light = self::luminance($solid);
                $entries[] = ['color' => $solid, 'light' => $light, 'neutral' => self::neutral($solid, $light)];
            }
        }
        if ($entries === []) {
            return self::withSurfaces($defaultInk, $defaultAccent, $darkPaper ?? $defaultPaper, $defaultPop);
        }

        $byLight = $entries;
        usort($byLight, fn (array $a, array $b) => $a['light'] <=> $b['light']);
        $neutrals = array_values(array_filter($byLight, fn (array $entry) => $entry['neutral']));
        $darkest = $neutrals[0] ?? null;
        $lightest = $neutrals === [] ? null : $neutrals[array_key_last($neutrals)];
        // Solo un neutro oscuro sirve de papel. Un color de marca oscuro (azul marino, verde botella) pasa a ser la tinta.
        $dark = $darkPaper !== null || ($entries[0]['neutral'] && $entries[0]['light'] < self::DARK_LUMINANCE);
        $paper = $darkPaper ?? match (true) {
            $dark => $darkest['color'],
            $lightest !== null && $lightest['light'] >= 0.5 => $lightest['color'],
            default => $defaultPaper,
        };
        $brandInk = $byLight[0]['light'] < self::DARK_LUMINANCE ? $byLight[0]['color'] : null;
        // Sobre cualquier papel se lee el blanco o el negro.
        $inks = [...($dark ? [$lightest['color'] ?? null] : [$darkest['color'] ?? null, $brandInk, $defaultInk]), '#000000', '#ffffff'];
        $ink = array_find($inks, fn (?string $color) => $color !== null && self::contrast($color, $paper) >= 4.5);

        $vivid = [];
        foreach ($entries as ['color' => $color, 'neutral' => $neutral]) {
            if (! $neutral) {
                $vivid[] = ['color' => $color, 'contrast' => self::contrast($color, $paper)];
            }
        }
        usort($vivid, fn (array $a, array $b) => $b['contrast'] <=> $a['contrast']);
        // Un vivo claro (amarillo sobre blanco) sigue siendo el color de la marca si no hay otro que contraste más.
        $ranked = [];
        foreach ([3, 1.3] as $minimum) {
            $ranked = $ranked ?: array_values(array_filter($vivid, fn (array $entry) => $entry['contrast'] >= $minimum));
        }
        $accent = $ranked[0]['color'] ?? (self::contrast($defaultAccent, $paper) >= 3 ? $defaultAccent : $ink);
        $accentKey = strtolower(self::expanded($accent));
        $pop = array_find($ranked, fn (array $entry) => strtolower(self::expanded($entry['color'])) !== $accentKey)['color'] ?? $accent;

        return self::withSurfaces($ink, $accent, $paper, $pop);
    }

    /**
     * Las tarjetas son blancas salvo que desaparezcan sobre el papel; entonces se tiñen con la tinta.
     * `block` es un segundo bloque junto al acento: la tinta, o su versión aclarada si la marca usa el mismo color para ambos.
     */
    public static function withSurfaces(string $ink, string $accent, string $paper, string $pop): array
    {
        $dark = self::luminance($paper) < self::DARK_LUMINANCE;
        $card = ! $dark && self::contrast('#ffffff', $paper) >= 1.08 ? '#ffffff' : self::mix($paper, $ink, $dark ? 0.12 : 0.07);

        $block = self::contrast($ink, $accent) >= 1.3 ? $ink : self::mix($ink, $paper, 0.25);

        return compact('ink', 'accent', 'paper', 'pop', 'card', 'block');
    }

    public static function contrast(string $first, string $second): float
    {
        [$a, $b] = [self::luminance($first) + 0.05, self::luminance($second) + 0.05];

        return max($a, $b) / min($a, $b);
    }

    /** Negro o blanco: el que más contrasta con el fondo. */
    public static function extreme(string $surface): string
    {
        return self::contrast('#000000', $surface) >= self::contrast('#ffffff', $surface) ? '#000000' : '#ffffff';
    }

    public static function mix(string $from, string $to, float $amount): string
    {
        return self::hex(array_map(fn (int $channel, int $target): float => $channel * (1 - $amount) + $target * $amount, self::channels($from), self::channels($to)));
    }

    public static function expanded(string $color): string
    {
        $digits = substr($color, 1);

        return strlen($digits) <= 4 ? implode('', array_map(fn (string $digit) => str_repeat($digit, 2), str_split($digits))) : $digits;
    }

    /** Forma única de un color, con opacidad, para compararlo. */
    public static function key(string $color): string
    {
        $digits = strtolower(self::expanded($color));

        return '#'.(strlen($digits) === 6 ? $digits.'ff' : $digits);
    }

    /** Un color con la opacidad de otro. */
    public static function withOpacityOf(string $color, string $other): string
    {
        $alpha = substr(self::key($other), 7);

        return '#'.substr(self::expanded($color), 0, 6).($alpha === 'ff' ? '' : $alpha);
    }

    public static function isTransparent(string $color): bool
    {
        return str_ends_with(self::key($color), '00');
    }

    public static function luminance(string $color): float
    {
        // Corregir un diseño grande mide cientos de miles de contrastes: los 256 valores de un canal se calculan una vez.
        static $linear = null;
        $linear ??= array_map(fn (int $value): float => $value / 255 <= 0.04045 ? $value / 255 / 12.92 : (($value / 255 + 0.055) / 1.055) ** 2.4, range(0, 255));
        $rgb = hexdec(substr(self::expanded($color), 0, 6));

        return 0.2126 * $linear[$rgb >> 16] + 0.7152 * $linear[$rgb >> 8 & 0xFF] + 0.0722 * $linear[$rgb & 0xFF];
    }

    private static function channels(string $color): array
    {
        return array_map(hexdec(...), str_split(substr(self::expanded($color), 0, 6), 2));
    }

    /**
     * Redondea como `Math.round` en el editor. En PHP 8.3, `round()` corrige antes la precisión y a veces da un valor más.
     *
     * @param  list<float>  $channels
     */
    private static function hex(array $channels): string
    {
        return '#'.implode('', array_map(fn (float $channel): string => sprintf('%02x', (int) floor($channel + 0.5)), $channels));
    }

    private static function opaque(string $color): string
    {
        $digits = self::expanded($color);
        if (strlen($digits) === 6) {
            return $color;
        }
        if (strtolower(substr($digits, 6, 2)) === 'ff') {
            return '#'.substr($digits, 0, 6);
        }
        $alpha = hexdec(substr($digits, 6, 2)) / 255;

        return self::hex(array_map(fn (int $channel): float => $channel * $alpha + 255 * (1 - $alpha), self::channels($color)));
    }

    public static function isNeutral(string $color): bool
    {
        $solid = self::opaque($color);

        return self::neutral($solid, self::luminance($solid));
    }

    private static function neutral(string $color, float $light): bool
    {
        $rgb = self::channels($color);
        $max = max($rgb);
        $min = min($rgb);
        $saturation = $max === $min ? 0 : ($max - $min) / (255 - abs($max + $min - 255));

        // Un blanco roto tiene mucha saturación con muy poco color.
        return $saturation < 0.25 || $max - $min < 26 || $light > 0.9 || $light < 0.04;
    }
}
