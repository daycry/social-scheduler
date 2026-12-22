<?php

namespace App\Services\Studio;

/**
 * Devuelve la legibilidad a los textos y figuras que la tenían antes de cambiar los colores de un diseño, y no deja peor a los textos que ya se leían mal.
 * Cada color ajustado guarda en el tema de su capa el de la marca, el fondo y el contraste pedidos: así el siguiente kit parte del color de la marca.
 */
final class StudioContrastRepair
{
    /** Como en `StudioTemplatePalette`: un color de marca claro sigue siendo el de la marca. */
    private const FIGURE_MINIMUM = 1.3;

    /** Puntos de una figura, en fracciones de su ancho y su alto, donde se busca una foto debajo. */
    private const VEIL_SAMPLES = [0.1, 0.5, 0.9];

    /** Un papel de la plantilla con color propio vale siempre ese color; solo un ajuste tiene un valor distinto. */
    public static function repaired(array $role): bool
    {
        return isset($role['color'], $role['on']) && $role['value'] !== $role['color'];
    }

    /** Quita los ajustes de las capas que la persona ha vuelto a colorear: su color manda. */
    public static function withoutStale(array $document): array
    {
        return StudioAutomation::visit($document, fn (array $element): array => self::repaired($element['theme']['fill'] ?? []) && ! StudioTemplateTheme::follows($element, 'fill')
            ? self::withFillRole($element, null)
            : $element);
    }

    /** Devuelve a cada capa ajustada el color de la marca. */
    public static function undo(array $document): array
    {
        return StudioAutomation::visit($document, function (array $element): array {
            $role = $element['theme']['fill'] ?? [];

            return self::repaired($role) ? self::withFillRole(array_replace($element, ['fill' => $role['color']]), null) : $element;
        });
    }

    /**
     * Los dos documentos tienen las mismas capas en el mismo orden.
     *
     * @param  list<string>  $brand  colores del kit que se aplica
     */
    public static function apply(array $before, array $after, array $brand): array
    {
        foreach ($after['pages'] as $index => &$page) {
            $original = $before['pages'][$index];
            $layers = self::repairedLayers(self::layers($original['elements'], $page['elements']), StudioPageSurface::of($original['background'], $page['background']), $brand);
            $page['elements'] = self::withLayers($page['elements'], $layers);
        }
        unset($page);

        return $after;
    }

    /**
     * Capas de una página de abajo arriba, sin grupos.
     *
     * @param  list<float>  $matrix  del sistema de las capas al de la página, como `DOMMatrix`: [a, b, c, d, e, f]
     * @return list<array{old: array, new: array, matrix: list<float>, height: float, opacity: float}>
     */
    private static function layers(array $originals, array $elements, array $matrix = [1, 0, 0, 1, 0, 0], float $opacity = 1): array
    {
        $layers = [];
        foreach ($elements as $index => $element) {
            $height = $element['type'] === 'table' ? array_sum(StudioTableLayout::rowHeights($element['table'], $element['width'])) : $element['height'];
            $placed = self::placed($element, $height, $matrix);
            $alpha = ($element['visible'] ?? true) ? $opacity * ($element['opacity'] ?? 1) : 0;
            array_push($layers, ...($element['type'] === 'group'
                ? self::layers($originals[$index]['elements'], $element['elements'], $placed, $alpha)
                : [['old' => $originals[$index], 'new' => $element, 'matrix' => $placed, 'height' => $height, 'opacity' => $alpha]]));
        }

        return $layers;
    }

    /** Devuelve cada capa a su sitio, en el orden en que las dio `layers`. */
    private static function withLayers(array $elements, array &$layers): array
    {
        foreach ($elements as $index => $element) {
            $elements[$index] = $element['type'] === 'group'
                ? array_replace($element, ['elements' => self::withLayers($element['elements'], $layers)])
                : array_shift($layers)['new'];
        }

        return $elements;
    }

    private static function repairedLayers(array $layers, StudioPageSurface $page, array $brand): array
    {
        $centers = array_map(fn (array $layer): array => StudioPageSurface::point($layer, 0.5, 0.5), $layers);
        foreach ($layers as $index => $layer) {
            $layers[$index]['new'] = $layer['new'] = self::repairedLayer($layer, $page, $brand, $centers[$index], array_slice($centers, $index + 1));
            $page->add($layer);
        }

        return $layers;
    }

    /**
     * @param  list<string>  $brand
     * @param  array{0: float, 1: float}  $center
     * @param  list<array{0: float, 1: float}>  $above  centros de las capas que tiene encima
     */
    private static function repairedLayer(array $layer, StudioPageSurface $page, array $brand, array $center, array $above): array
    {
        ['old' => $original, 'new' => $element, 'opacity' => $opacity] = $layer;
        // Medir los colores de debajo es lo más caro: solo se hace cuando de verdad hacen falta.
        $surface = fn (): ?array => $page->at($center);
        if ($element['type'] === 'table') {
            return array_replace($element, ['table' => self::dataTexts($original['table'], $element['table'], ['headerColor' => 'headerFill', 'textColor' => 'cellFill'], $surface)]);
        }
        if ($element['type'] === 'chart') {
            return isset($element['chart']['style'])
                ? array_replace_recursive($element, ['chart' => ['style' => self::dataTexts($original['chart']['style'] ?? [], $element['chart']['style'], ['text_color' => 'background', 'axis_color' => 'background'], $surface)]])
                : $element;
        }
        if ($element['type'] === 'text' ? $page->onMedia($center) : self::veils($layer, $above, $page)) {
            return self::keepColors($original, $element);
        }

        return $page->onMedia($center) ? $element : self::repair($original, $element, $surface, $opacity, $brand);
    }

    /** Una figura translúcida sobre una foto o un vídeo se eligió para esa imagen y para el texto que lleva encima. */
    private static function veils(array $layer, array $above, StudioPageSurface $page): bool
    {
        if (! in_array($layer['new']['type'], StudioPageSurface::FIGURES, true)) {
            return false;
        }
        $alphas = array_map(fn (string $color): float => StudioPageSurface::alpha($color) * $layer['opacity'], StudioPageSurface::colors($layer['old']['fill'] ?? ''));
        if (max($alphas) <= 0 || min($alphas) >= 1) {
            return false;
        }
        foreach (self::VEIL_SAMPLES as $x) {
            foreach (self::VEIL_SAMPLES as $y) {
                if ($page->onMedia(StudioPageSurface::point($layer, $x, $y))) {
                    return true;
                }
            }
        }

        return array_any($above, fn (array $point): bool => StudioPageSurface::contains($layer, $point) && $page->onMedia($point));
    }

    /** No se puede medir el contraste con una foto: lo que va encima conserva los colores con los que se diseñó. */
    private static function keepColors(array $original, array $element): array
    {
        $follows = fn (string $property): bool => array_any(array_keys($element['theme'] ?? []), fn (string $path): bool => str_starts_with($path, $property) && StudioTemplateTheme::follows($element, $path));
        foreach (['fill', 'stroke', 'shadow'] as $property) {
            if (isset($original[$property]) && ! $follows($property)) {
                $element[$property] = $original[$property];
            }
        }

        return self::repaired($original['theme']['fill'] ?? []) ? self::withFillRole($element, $original['theme']['fill']) : $element;
    }

    /**
     * Los textos de tablas y gráficos con relleno translúcido se leen sobre la mezcla con lo que haya debajo.
     *
     * @param  array<string, string>  $texts  propiedad del texto => propiedad de su relleno
     * @param  callable(): ?list<array{0: string, 1: string}>  $surface
     */
    private static function dataTexts(array $original, array $style, array $texts, callable $surface): array
    {
        foreach ($texts as $text => $fill) {
            if (! isset($style[$text], $style[$fill]) || StudioPageSurface::alpha($style[$fill]) >= 1) {
                continue;
            }
            // El original de un gráfico puede no tener este color: vale el que lleva ahora.
            $kept = $original[$text] ?? $style[$text];
            $behind = StudioPageSurface::painted($original[$fill] ?? $style[$fill], $style[$fill], $surface());
            if ($behind === null) {
                $style[$text] = $kept;

                continue;
            }
            if ($style[$text] === $kept && self::unchanged($behind)) {
                continue;
            }
            $read = self::read($kept, $behind, StudioTemplatePalette::TEXT_LEGIBLE) ?: $behind;
            if (self::worst($style[$text], $read) < StudioTemplatePalette::TEXT_LEGIBLE) {
                $style[$text] = self::worst($kept, $read) >= StudioTemplatePalette::TEXT_LEGIBLE ? $kept : self::shade($style[$text], $read, StudioTemplatePalette::TEXT_MINIMUM);
            }
        }

        return $style;
    }

    /**
     * @param  callable(): list<array{0: string, 1: string}>  $surface
     * @param  list<string>  $brand
     */
    private static function repair(array $original, array $element, callable $surface, float $opacity, array $brand): array
    {
        $text = $element['type'] === 'text';
        $fill = $element['fill'] ?? null;
        $oldFill = $original['fill'] ?? null;
        if ((! $text && ! in_array($element['type'], StudioPageSurface::FIGURES, true)) || ! is_string($fill) || ! is_string($oldFill) || StudioTemplateTheme::follows($element, 'fill')) {
            return $element;
        }
        $role = $original['theme']['fill'] ?? [];
        $adjusted = self::repaired($role);
        $sameBrand = $adjusted && $fill === $role['color'];
        // Con el mismo color de marca, un ajuste que no se puede volver a medir sigue siendo el mejor que hay.
        $unmeasured = $sameBrand ? self::withFillRole(array_replace($element, ['fill' => $oldFill]), $role) : $element;
        if (StudioPageSurface::alpha($fill) < StudioPageSurface::VISIBLE_OPACITY || $opacity < StudioPageSurface::VISIBLE_OPACITY) {
            return $unmeasured;
        }
        $surface = $surface();
        if ($sameBrand && self::unchanged($surface)) {
            return self::worst($fill, $surface) >= $role['min'] ? $element : $unmeasured;
        }
        $legible = $text ? StudioTemplatePalette::TEXT_LEGIBLE : self::FIGURE_MINIMUM;
        $read = self::read($oldFill, $surface, $legible);
        if ($read === []) {
            if (! $text || ($fill === $oldFill && self::unchanged($surface))) {
                return $unmeasured;
            }
            $read = $surface;
        }
        // Al texto que ya se leía mal se le pide que se lea; al resto, el contraste que tenía si no llegaba al mínimo.
        $own = min(array_map(fn (array $pair): float => StudioTemplatePalette::contrast($oldFill, $pair[0]), $read));
        $minimum = $adjusted ? $role['min'] : max($legible, min($text ? StudioTemplatePalette::TEXT_MINIMUM : self::FIGURE_MINIMUM, $own));
        if (self::worst($fill, $read) >= $minimum) {
            return $element;
        }
        $shade = ($text && $minimum <= $legible ? self::readable($brand, $fill, $read) : null) ?? self::shade($fill, $read, $minimum);
        if ($shade === $fill) {
            return $element;
        }
        [, $worst] = array_find($read, fn (array $pair): bool => self::worst($fill, [$pair]) < $minimum);

        return self::withFillRole(array_replace($element, ['fill' => $shade]), ['color' => $fill, 'on' => $worst, 'min' => $minimum, 'value' => $shade]);
    }

    /** El color de la marca que mejor se lee o, si no hay ninguno que se lea, blanco o negro. */
    private static function readable(array $brand, string $fill, array $surface): ?string
    {
        foreach ([$brand, ['#000000', '#ffffff']] as $colors) {
            $contrasts = [];
            foreach ($colors as $color) {
                $contrasts[StudioTemplatePalette::withOpacityOf($color, $fill)] = self::worst($color, $surface);
            }
            if ($contrasts !== [] && max($contrasts) >= StudioTemplatePalette::TEXT_LEGIBLE) {
                return array_search(max($contrasts), $contrasts, true);
            }
        }

        return null;
    }

    /**
     * Tono más parecido a un color que alcanza el contraste pedido. Sobre varios colores a la vez puede no haberlo: entonces vale el que se lea y,
     * si tampoco lo hay, el propio color, salvo que se confunda con el fondo.
     */
    private static function shade(string $fill, array $surface, float $minimum): string
    {
        $contrasts = [$fill => self::worst($fill, $surface)];
        foreach (range(1, 20) as $step) {
            foreach (['#000000', '#ffffff'] as $target) {
                $shade = StudioTemplatePalette::withOpacityOf(StudioTemplatePalette::mix($fill, $target, $step / 20), $fill);
                $contrasts[$shade] ??= self::worst($shade, $surface);
            }
        }

        return array_find_key($contrasts, fn (float $contrast): bool => $contrast >= $minimum)
            ?? array_find_key($contrasts, fn (float $contrast): bool => $contrast >= StudioTemplatePalette::TEXT_LEGIBLE)
            ?? ($contrasts[$fill] >= self::FIGURE_MINIMUM ? $fill : array_search(max($contrasts), $contrasts, true));
    }

    private static function withFillRole(array $element, ?array $role): array
    {
        $theme = array_filter(array_replace($element['theme'] ?? [], ['fill' => $role]));

        return array_replace(array_diff_key($element, ['theme' => true]), $theme === [] ? [] : ['theme' => $theme]);
    }

    /**
     * Sitúa una capa como el editor: mide desde su esquina, gira alrededor de ella y se voltea sobre su centro.
     *
     * @param  list<float>  $matrix  del sistema que la contiene
     * @return list<float>
     */
    private static function placed(array $element, float $height, array $matrix): array
    {
        [$a, $b, $c, $d, $e, $f] = $matrix;
        [$x, $y] = [$element['x'], $element['y']];
        $angle = deg2rad($element['rotation'] ?? 0);
        [$sin, $cos] = [sin($angle), cos($angle)];
        [$scaleX, $scaleY] = [$element['scaleX'] ?? 1, $element['scaleY'] ?? 1];
        $right = [($a * $cos + $c * $sin) * $scaleX, ($b * $cos + $d * $sin) * $scaleX];
        $down = [($c * $cos - $a * $sin) * $scaleY, ($d * $cos - $b * $sin) * $scaleY];
        $corner = [$a * $x + $c * $y + $e, $b * $x + $d * $y + $f];
        if ($element['flipX'] ?? false) {
            $corner = [$corner[0] + $right[0] * $element['width'], $corner[1] + $right[1] * $element['width']];
            $right = [-$right[0], -$right[1]];
        }
        if ($element['flipY'] ?? false) {
            $corner = [$corner[0] + $down[0] * $height, $corner[1] + $down[1] * $height];
            $down = [-$down[0], -$down[1]];
        }

        return [...$right, ...$down, ...$corner];
    }

    /**
     * En un degradado solo cuentan los colores sobre los que ya se leía.
     *
     * @param  list<array{0: string, 1: string}>  $surface
     * @return list<array{0: string, 1: string}>
     */
    private static function read(string $color, array $surface, float $legible): array
    {
        return array_values(array_filter($surface, fn (array $pair): bool => StudioTemplatePalette::contrast($color, $pair[0]) >= $legible));
    }

    /** @param list<array{0: string, 1: string}> $surface */
    private static function unchanged(array $surface): bool
    {
        return array_all($surface, fn (array $pair): bool => $pair[0] === $pair[1]);
    }

    /** @param list<array{0: string, 1: string}> $surface */
    private static function worst(string $color, array $surface): float
    {
        return min(array_map(fn (array $pair): float => StudioTemplatePalette::contrast($color, $pair[1]), $surface));
    }
}
