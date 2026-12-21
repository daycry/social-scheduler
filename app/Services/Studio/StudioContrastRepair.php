<?php

namespace App\Services\Studio;

/**
 * Devuelve la legibilidad a los textos y figuras que la tenían antes de cambiar los colores de un diseño.
 * Cada color ajustado guarda en el tema de su capa el de la marca, el fondo y el contraste pedidos: así el siguiente kit parte del color de la marca.
 */
final class StudioContrastRepair
{
    private const TEXT_MINIMUM = 4.5;

    /** Como en `StudioTemplatePalette`: un color de marca claro sigue siendo el de la marca. */
    private const FIGURE_MINIMUM = 1.3;

    /** Por debajo de este contraste el original ya se leía mal a propósito, por ejemplo una marca de agua. */
    private const TEXT_LEGIBLE = 3.0;

    /** Una capa más transparente es un adorno: ni tapa lo que hay debajo ni necesita contraste. */
    private const VISIBLE_OPACITY = 0.5;

    private const FIGURES = ['rect', 'ellipse', 'triangle', 'path'];

    /** Un papel de la plantilla con color propio vale siempre ese color; solo un ajuste tiene un valor distinto. */
    public static function repaired(array $role): bool
    {
        return isset($role['color'], $role['on']) && $role['value'] !== $role['color'];
    }

    /** Devuelve a cada capa ajustada el color de la marca. Si la persona lo ha cambiado después, conserva el suyo. */
    public static function undo(array $document): array
    {
        return StudioAutomation::visit($document, function (array $element): array {
            $role = $element['theme']['fill'] ?? null;
            if ($role === null || ! self::repaired($role)) {
                return $element;
            }
            if (StudioTemplateTheme::follows($element, 'fill')) {
                $element['fill'] = $role['color'];
            }

            return self::withFillRole($element, null);
        });
    }

    /** Los dos documentos tienen las mismas capas en el mismo orden. */
    public static function apply(array $before, array $after): array
    {
        foreach ($after['pages'] as $index => &$page) {
            $original = $before['pages'][$index];
            $page['elements'] = self::elements(
                $original['elements'], $page['elements'],
                self::pageSurface($original['background']), self::pageSurface($page['background']),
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
            [$x, $y, $width, $height] = self::box($element);
            $center = [$x + $width / 2, $y + $height / 2];
            $below = self::covering(array_slice($originals, 0, $index), $center);
            $oldSurface = $below === null ? $originalSurface : self::surface($below);
            $newSurface = $below === null ? $surface : self::surface(self::covering(array_slice($elements, 0, $index), $center));
            $elements[$index] = match (true) {
                $element['type'] === 'group' => array_replace($element, ['elements' => self::elements($originals[$index]['elements'], $element['elements'], $oldSurface, $newSurface)]),
                $element['type'] === 'table' => array_replace($element, ['table' => self::dataTexts($originals[$index]['table'], $element['table'], ['headerColor' => 'headerFill', 'textColor' => 'cellFill'], $newSurface)]),
                $element['type'] === 'chart' && isset($element['chart']['style']) => array_replace_recursive($element, ['chart' => ['style' => self::dataTexts($originals[$index]['chart']['style'] ?? [], $element['chart']['style'], ['text_color' => 'background', 'axis_color' => 'background'], $newSurface)]]),
                $newSurface === null => $element['type'] === 'text' ? self::keepColors($originals[$index], $element) : $element,
                $oldSurface !== null => self::repair($originals[$index], $element, $oldSurface, $newSurface),
                default => $element,
            };
        }

        return $elements;
    }

    /** No se puede medir el contraste con una foto: el texto que va encima conserva los colores con los que se diseñó. */
    private static function keepColors(array $original, array $element): array
    {
        foreach (['fill', 'stroke', 'shadow'] as $property) {
            $followed = array_any(array_keys($element['theme'] ?? []), fn (string $path): bool => str_starts_with($path, $property) && StudioTemplateTheme::follows($element, $path));
            if (isset($original[$property]) && ! $followed) {
                $element[$property] = $original[$property];
            }
        }
        $role = $original['theme']['fill'] ?? null;

        return $role !== null && self::repaired($role) ? self::withFillRole($element, $role) : $element;
    }

    /**
     * Los textos de tablas y gráficos con relleno transparente se leen sobre lo que haya debajo.
     *
     * @param  array<string, string>  $texts  propiedad del texto => propiedad de su relleno
     * @param  list<string>|null  $surface
     */
    private static function dataTexts(array $original, array $style, array $texts, ?array $surface): array
    {
        foreach ($texts as $text => $fill) {
            if (! isset($style[$text], $style[$fill]) || ! StudioTemplatePalette::isTransparent($style[$fill])) {
                continue;
            }
            $kept = $original[$text] ?? $style[$text];
            if ($surface === null) {
                $style[$text] = $kept;
            } elseif (self::worst($style[$text], $surface) < self::TEXT_LEGIBLE) {
                $style[$text] = self::worst($kept, $surface) >= self::TEXT_LEGIBLE ? $kept : StudioTemplatePalette::extreme($surface[0]);
            }
        }

        return $style;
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
        $role = $original['theme']['fill'] ?? null;
        $minimum = $role !== null && self::repaired($role) && StudioTemplateTheme::follows($original, 'fill')
            ? $role['min']
            : min(self::worst($oldFill, $oldSurface), $text ? self::TEXT_MINIMUM : self::FIGURE_MINIMUM);
        if ($minimum < ($text ? self::TEXT_LEGIBLE : self::FIGURE_MINIMUM) || self::worst($fill, $newSurface) >= $minimum) {
            return $element;
        }
        foreach (range(1, 20) as $step) {
            foreach (['#000000', '#ffffff'] as $target) {
                $shade = StudioTemplatePalette::mix($fill, $target, $step / 20);
                if (self::worst($shade, $newSurface) >= $minimum) {
                    $worst = array_find($newSurface, fn (string $color): bool => self::worst($fill, [$color]) < $minimum);

                    return self::withFillRole(array_replace($element, ['fill' => $shade]), ['color' => $fill, 'on' => $worst, 'min' => $minimum, 'value' => $shade]);
                }
            }
        }

        return $element;
    }

    private static function withFillRole(array $element, ?array $role): array
    {
        $theme = array_filter(array_replace($element['theme'] ?? [], ['fill' => $role]));

        return array_replace(array_diff_key($element, ['theme' => true]), $theme === [] ? [] : ['theme' => $theme]);
    }

    /**
     * Capa opaca más cercana por debajo que contiene un punto. Las capas de un grupo miden desde la esquina de su grupo.
     *
     * @param  list<array>  $elements  capas de abajo arriba
     * @param  array{0: float|int, 1: float|int}  $point
     */
    private static function covering(array $elements, array $point): ?array
    {
        foreach (array_reverse($elements) as $element) {
            [$left, $top, $width, $height] = self::box($element);
            if (! self::visible($element) || $point[0] < $left || $point[0] > $left + $width || $point[1] < $top || $point[1] > $top + $height) {
                continue;
            }
            $layer = $element['type'] === 'group'
                ? self::covering($element['elements'], [($point[0] - $left) / ($element['scaleX'] ?? 1), ($point[1] - $top) / ($element['scaleY'] ?? 1)])
                : (self::covers($element) ? $element : null);
            if ($layer !== null) {
                return $layer;
            }
        }

        return null;
    }

    private static function covers(array $element): bool
    {
        return match (true) {
            in_array($element['type'], ['image', 'video'], true) => true,
            in_array($element['type'], self::FIGURES, true) => array_any(self::colors($element['fill'] ?? ''), self::opaque(...)),
            default => false,
        };
    }

    private static function visible(array $element): bool
    {
        return ($element['visible'] ?? true) && ($element['opacity'] ?? 1) >= self::VISIBLE_OPACITY;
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

    /**
     * Una página transparente se ve sobre blanco.
     *
     * @return list<string>
     */
    private static function pageSurface(mixed $background): array
    {
        return array_map(fn (string $color): string => StudioTemplatePalette::isTransparent($color) ? '#ffffff' : $color, self::colors($background));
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
