<?php

namespace App\Services\Studio;

/** Palette roles for the system catalog. The editor uses the same rules in palette.js. */
final class StudioTemplatePalette
{
    private const DARK_LUMINANCE = 0.1;

    public static function resolve(array $defaults, array $colors, ?string $darkPaper = null): array
    {
        [$defaultInk, $defaultAccent, $defaultPaper, $defaultPop] = $defaults;
        $paperFallback = $darkPaper ?? $defaultPaper;
        $entries = [];
        foreach ($colors as $color) {
            if (StudioDocument::color($color)) {
                $solid = self::opaque($color);
                $light = self::luminance($solid);
                $entries[] = ['color' => $solid, 'light' => $light, 'neutral' => self::neutral($solid, $light)];
            }
        }
        if ($entries === []) {
            return ['ink' => $defaultInk, 'accent' => $defaultAccent, 'paper' => $paperFallback, 'pop' => $defaultPop];
        }

        $neutrals = array_filter($entries, fn (array $entry) => $entry['neutral']);
        usort($neutrals, fn (array $a, array $b) => $a['light'] <=> $b['light']);
        $darkest = $neutrals[0] ?? null;
        $lightest = $neutrals[array_key_last($neutrals)] ?? null;
        $dark = $darkPaper !== null || $entries[0]['light'] < self::DARK_LUMINANCE;
        $lightPaper = ($lightest['light'] ?? 0) >= self::DARK_LUMINANCE ? $lightest['color'] : $paperFallback;
        $paper = $darkPaper ?? ($dark ? ($darkest['color'] ?? $paperFallback) : $lightPaper);
        $ink = $dark ? ($lightest['color'] ?? '#ffffff') : ($darkest['color'] ?? $defaultInk);

        $surface = self::luminance($paper) + 0.05;
        $ranked = [];
        foreach ($entries as ['color' => $color, 'light' => $light, 'neutral' => $neutral]) {
            $ratio = max($light + 0.05, $surface) / min($light + 0.05, $surface);
            if (! $neutral && $ratio >= 3) {
                $ranked[] = ['color' => $color, 'contrast' => $ratio];
            }
        }
        usort($ranked, fn (array $a, array $b) => $b['contrast'] <=> $a['contrast']);
        $accent = $ranked[0]['color'] ?? $defaultAccent;
        $accentKey = strtolower(self::expanded($accent));
        $pop = $accent;
        foreach ($ranked as ['color' => $color]) {
            if (strtolower(self::expanded($color)) !== $accentKey) {
                $pop = $color;
                break;
            }
        }

        return compact('ink', 'accent', 'paper', 'pop');
    }

    public static function expanded(string $color): string
    {
        $digits = substr($color, 1);

        return strlen($digits) <= 4 ? implode('', array_map(fn (string $digit) => str_repeat($digit, 2), str_split($digits))) : $digits;
    }

    public static function luminance(string $color): float
    {
        $luminance = 0.0;
        $rgb = self::channels($color);
        foreach ([0.2126, 0.7152, 0.0722] as $index => $weight) {
            $channel = $rgb[$index] / 255;
            $luminance += $weight * ($channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4);
        }

        return $luminance;
    }

    private static function channels(string $color): array
    {
        return array_map(hexdec(...), str_split(substr(self::expanded($color), 0, 6), 2));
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

        return '#'.implode('', array_map(
            fn (int $channel) => sprintf('%02x', (int) round($channel * $alpha + 255 * (1 - $alpha))),
            self::channels($color),
        ));
    }

    private static function neutral(string $color, float $light): bool
    {
        $rgb = self::channels($color);
        $max = max($rgb);
        $min = min($rgb);
        $saturation = $max === $min ? 0 : ($max - $min) / (255 - abs($max + $min - 255));

        return $saturation < 0.25 || $light > 0.9 || $light < 0.04;
    }
}
