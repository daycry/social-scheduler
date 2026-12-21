<?php

namespace App\Services\Studio;

/** Devuelve la legibilidad a los textos y figuras que la tenían antes de cambiar los colores de un diseño. */
final class StudioContrastRepair
{
    private const TEXT_MINIMUM = 4.5;

    private const FIGURE_MINIMUM = 2.0;

    /** Por debajo de este contraste el original ya se leía mal a propósito, por ejemplo una marca de agua. */
    private const TEXT_LEGIBLE = 3.0;

    /** Una capa más transparente es un adorno: ni tapa lo que hay debajo ni necesita contraste. */
    private const VISIBLE_OPACITY = 0.5;

    private const FIGURES = ['rect', 'ellipse', 'triangle', 'path'];

    /** Los dos documentos tienen las mismas capas en el mismo orden. */
    public static function apply(array $before, array $after): array
    {
        foreach ($after['pages'] as $index => &$page) {
            $original = $before['pages'][$index];
            $page['elements'] = self::elements(
                $original['elements'], $page['elements'],
                self::colors($original['background']), self::colors($page['background']),
            );
        }
        unset($page);

        return $after;
    }

    /**
     * @param  list<string>|null  $originalSurface  colores del fondo, o null si es una foto
     * @param  list<string>|null  $surface
     */
    private static function elements(array $originals, array $elements, ?array $originalSurface, ?array $surface): array
    {
        foreach ($elements as $index => $element) {
            $below = self::below($originals, $index);
            $oldSurface = $below === null ? $originalSurface : self::surface($originals[$below]);
            $newSurface = $below === null ? $surface : self::surface($elements[$below]);
            if ($element['type'] === 'group') {
                $elements[$index]['elements'] = self::elements($originals[$index]['elements'], $element['elements'], $oldSurface, $newSurface);
            } elseif ($oldSurface !== null && $newSurface !== null) {
                $elements[$index] = self::repair($originals[$index], $element, $oldSurface, $newSurface);
            }
        }

        return $elements;
    }

    private static function repair(array $original, array $element, array $oldSurface, array $newSurface): array
    {
        $text = $element['type'] === 'text';
        $fill = $element['fill'] ?? null;
        $oldFill = $original['fill'] ?? null;
        if ((! $text && ! in_array($element['type'], self::FIGURES, true)) || ! is_string($fill) || ! is_string($oldFill)
            || ! self::opaque($fill) || ($element['opacity'] ?? 1) < self::VISIBLE_OPACITY || ($fill === $oldFill && $oldSurface === $newSurface) || StudioTemplateTheme::follows($element, 'fill')) {
            return $element;
        }
        $previous = self::worst($oldFill, $oldSurface);
        $minimum = min($previous, $text ? self::TEXT_MINIMUM : self::FIGURE_MINIMUM);
        if ($minimum < ($text ? self::TEXT_LEGIBLE : self::FIGURE_MINIMUM) || self::worst($fill, $newSurface) >= $minimum) {
            return $element;
        }
        foreach (range(1, 20) as $step) {
            foreach (['#000000', '#ffffff'] as $target) {
                $shade = StudioTemplatePalette::mix($fill, $target, $step / 20);
                if (self::worst($shade, $newSurface) >= $minimum) {
                    return array_replace($element, ['fill' => $shade]);
                }
            }
        }

        return $element;
    }

    /** Capa opaca más cercana por debajo que contiene el centro de la capa indicada. */
    private static function below(array $elements, int $index): ?int
    {
        [$x, $y, $width, $height] = self::box($elements[$index]);
        [$centerX, $centerY] = [$x + $width / 2, $y + $height / 2];
        for ($candidate = $index - 1; $candidate >= 0; $candidate--) {
            [$left, $top, $boxWidth, $boxHeight] = self::box($elements[$candidate]);
            if ($centerX >= $left && $centerX <= $left + $boxWidth && $centerY >= $top && $centerY <= $top + $boxHeight && self::covers($elements[$candidate])) {
                return $candidate;
            }
        }

        return null;
    }

    private static function covers(array $element): bool
    {
        if (($element['visible'] ?? true) === false || ($element['opacity'] ?? 1) < self::VISIBLE_OPACITY) {
            return false;
        }

        return match (true) {
            in_array($element['type'], ['image', 'video'], true) => true,
            in_array($element['type'], self::FIGURES, true) => array_any(self::colors($element['fill'] ?? ''), self::opaque(...)),
            default => false,
        };
    }

    /** @return array{0: float|int, 1: float|int, 2: float|int, 3: float|int} */
    private static function box(array $element): array
    {
        return [$element['x'], $element['y'], $element['width'] * ($element['scaleX'] ?? 1), $element['height'] * ($element['scaleY'] ?? 1)];
    }

    /** @return list<string>|null */
    private static function surface(array $element): ?array
    {
        return in_array($element['type'], self::FIGURES, true) ? self::colors($element['fill']) : null;
    }

    /** @return list<string> */
    private static function colors(mixed $paint): array
    {
        return is_array($paint) ? array_column($paint['stops'], 'color') : [$paint];
    }

    private static function opaque(string $color): bool
    {
        if ($color === '') {
            return false;
        }
        $digits = StudioTemplatePalette::expanded($color);

        return strlen($digits) === 6 || hexdec(substr($digits, 6, 2)) >= 128;
    }

    private static function worst(string $color, array $surface): float
    {
        return min(array_map(fn (string $candidate): float => StudioTemplatePalette::contrast($color, $candidate), $surface));
    }
}
