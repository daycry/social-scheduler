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

    /** Una capa más transparente es un adorno que no necesita contraste, y una foto así no llega a tapar lo que hay debajo. */
    private const VISIBLE_OPACITY = 0.5;

    /** Varios degradados translúcidos superpuestos multiplican los colores posibles. */
    private const MAX_SURFACE = 32;

    /** Puntos de una figura, en fracciones de su ancho y su alto, donde se busca una foto debajo. */
    private const VEIL_SAMPLES = [0.1, 0.5, 0.9];

    private const MEDIA = ['image', 'video'];

    private const FIGURES = ['rect', 'ellipse', 'triangle', 'path'];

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

    /** Los dos documentos tienen las mismas capas en el mismo orden. */
    public static function apply(array $before, array $after): array
    {
        foreach ($after['pages'] as $index => &$page) {
            $original = $before['pages'][$index];
            // Una página transparente se ve sobre blanco.
            $background = self::painted($original['background'], $page['background'], [['#ffffff', '#ffffff']], 1);
            $layers = self::repairedLayers(self::layers($original['elements'], $page['elements']), $background);
            $page['elements'] = self::withLayers($page['elements'], $layers);
        }
        unset($page);

        return $after;
    }

    /**
     * Capas de una página de abajo arriba, sin grupos.
     *
     * @param  list<float>  $matrix  del sistema de las capas al de la página, como `DOMMatrix`: [a, b, c, d, e, f]
     * @return list<array{old: array, new: array, matrix: list<float>, opacity: float}>
     */
    private static function layers(array $originals, array $elements, array $matrix = [1, 0, 0, 1, 0, 0], float $opacity = 1): array
    {
        $layers = [];
        foreach ($elements as $index => $element) {
            $placed = self::placed($element, $matrix);
            $alpha = ($element['visible'] ?? true) ? $opacity * ($element['opacity'] ?? 1) : 0;
            array_push($layers, ...($element['type'] === 'group'
                ? self::layers($originals[$index]['elements'], $element['elements'], $placed, $alpha)
                : [['old' => $originals[$index], 'new' => $element, 'matrix' => $placed, 'opacity' => $alpha]]));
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

    /**
     * Una superficie es la lista de colores que puede haber en un punto, cada uno con el que tenía antes: [antes, después]. Es null sobre una foto o un vídeo.
     *
     * @param  list<array{0: string, 1: string}>  $background
     */
    private static function repairedLayers(array $layers, array $background): array
    {
        $centers = array_map(fn (array $layer): array => self::at($layer, 0.5, 0.5), $layers);
        $media = array_any($layers, fn (array $layer): bool => in_array($layer['new']['type'], self::MEDIA, true));
        foreach ($layers as $index => ['old' => $original, 'new' => $element, 'opacity' => $opacity]) {
            $behind = fn (array $point): ?array => self::surface(array_slice($layers, 0, $index), $point, $background);
            $surface = $behind($centers[$index]);
            $layers[$index]['new'] = match (true) {
                $element['type'] === 'table' => array_replace($element, ['table' => self::dataTexts($original['table'], $element['table'], ['headerColor' => 'headerFill', 'textColor' => 'cellFill'], $surface)]),
                $element['type'] === 'chart' && isset($element['chart']['style']) => array_replace_recursive($element, ['chart' => ['style' => self::dataTexts($original['chart']['style'] ?? [], $element['chart']['style'], ['text_color' => 'background', 'axis_color' => 'background'], $surface)]]),
                $element['type'] === 'text' && $surface === null, $media && self::veils($layers[$index], array_slice($centers, $index + 1), $behind) => self::keepColors($original, $element),
                $surface !== null => self::repair($original, $element, $surface, $opacity),
                default => $element,
            };
        }

        return $layers;
    }

    /**
     * Una figura translúcida sobre una foto o un vídeo se eligió para esa imagen y para el texto que lleva encima.
     *
     * @param  list<array{0: float, 1: float}>  $above  centros de las capas que tiene encima
     */
    private static function veils(array $layer, array $above, callable $behind): bool
    {
        if (! in_array($layer['new']['type'], self::FIGURES, true)) {
            return false;
        }
        $alphas = array_map(fn (string $color): float => self::alpha($color) * $layer['opacity'], self::colors($layer['old']['fill'] ?? ''));
        if (max($alphas) <= 0 || min($alphas) >= 1) {
            return false;
        }
        $points = array_filter($above, fn (array $point): bool => self::contains($layer, $point));
        foreach (self::VEIL_SAMPLES as $x) {
            foreach (self::VEIL_SAMPLES as $y) {
                $points[] = self::at($layer, $x, $y);
            }
        }

        return array_any($points, fn (array $point): bool => $behind($point) === null);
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
     * @param  list<array{0: string, 1: string}>|null  $surface
     */
    private static function dataTexts(array $original, array $style, array $texts, ?array $surface): array
    {
        foreach ($texts as $text => $fill) {
            if (! isset($style[$text], $style[$fill]) || self::alpha($style[$fill]) >= 1) {
                continue;
            }
            // El original de un gráfico puede no tener este color: vale el que lleva ahora.
            $kept = $original[$text] ?? $style[$text];
            $behind = self::painted($original[$fill] ?? $style[$fill], $style[$fill], $surface, 1);
            if ($behind === null) {
                $style[$text] = $kept;

                continue;
            }
            $read = self::read($kept, $behind, self::TEXT_LEGIBLE) ?: $behind;
            if (self::worst($style[$text], $read) < self::TEXT_LEGIBLE) {
                $style[$text] = self::worst($kept, $read) >= self::TEXT_LEGIBLE ? $kept : self::shade($style[$text], $read, self::TEXT_MINIMUM);
            }
        }

        return $style;
    }

    /** @param list<array{0: string, 1: string}> $surface */
    private static function repair(array $original, array $element, array $surface, float $opacity): array
    {
        $text = $element['type'] === 'text';
        $fill = $element['fill'] ?? null;
        $oldFill = $original['fill'] ?? null;
        if ((! $text && ! in_array($element['type'], self::FIGURES, true)) || ! is_string($fill) || ! is_string($oldFill) || StudioTemplateTheme::follows($element, 'fill')) {
            return $element;
        }
        $role = $original['theme']['fill'] ?? [];
        $adjusted = self::repaired($role);
        $sameBrand = $adjusted && $fill === $role['color'];
        // Con el mismo color de marca, un ajuste que no se puede volver a medir sigue siendo el mejor que hay.
        $unmeasured = $sameBrand ? self::withFillRole(array_replace($element, ['fill' => $oldFill]), $role) : $element;
        if (self::alpha($fill) < self::VISIBLE_OPACITY || $opacity < self::VISIBLE_OPACITY) {
            return $unmeasured;
        }
        if ($sameBrand && array_all($surface, fn (array $pair): bool => $pair[0] === $pair[1])) {
            return self::worst($fill, $surface) >= $role['min'] ? $element : $unmeasured;
        }
        $legible = $text ? self::TEXT_LEGIBLE : self::FIGURE_MINIMUM;
        $read = self::read($oldFill, $surface, $legible);
        if ($read === []) {
            return $unmeasured;
        }
        $minimum = $adjusted ? $role['min'] : min($text ? self::TEXT_MINIMUM : self::FIGURE_MINIMUM, ...array_map(fn (array $pair): float => StudioTemplatePalette::contrast($oldFill, $pair[0]), $read));
        if (self::worst($fill, $read) >= $minimum) {
            return $element;
        }
        $shade = self::shade($fill, $read, $minimum);
        if ($shade === $fill) {
            return $element;
        }
        [, $worst] = array_find($read, fn (array $pair): bool => self::worst($fill, [$pair]) < $minimum);

        return self::withFillRole(array_replace($element, ['fill' => $shade]), ['color' => $fill, 'on' => $worst, 'min' => $minimum, 'value' => $shade]);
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
            ?? array_find_key($contrasts, fn (float $contrast): bool => $contrast >= self::TEXT_LEGIBLE)
            ?? ($contrasts[$fill] >= self::FIGURE_MINIMUM ? $fill : array_search(max($contrasts), $contrasts, true));
    }

    private static function withFillRole(array $element, ?array $role): array
    {
        $theme = array_filter(array_replace($element['theme'] ?? [], ['fill' => $role]));

        return array_replace(array_diff_key($element, ['theme' => true]), $theme === [] ? [] : ['theme' => $theme]);
    }

    /**
     * Superficie que dejan unas capas en un punto de la página.
     *
     * @param  array{0: float, 1: float}  $point
     * @param  list<array{0: string, 1: string}>|null  $surface  lo que hay debajo de todas ellas
     * @return list<array{0: string, 1: string}>|null
     */
    private static function surface(array $layers, array $point, ?array $surface): ?array
    {
        foreach ($layers as $layer) {
            ['old' => $original, 'new' => $element, 'opacity' => $opacity] = $layer;
            $media = in_array($element['type'], self::MEDIA, true);
            if ((! $media && ! in_array($element['type'], self::FIGURES, true)) || ! self::contains($layer, $point)) {
                continue;
            }
            if (! $media) {
                $surface = self::painted($original['fill'] ?? '', $element['fill'] ?? '', $surface, $opacity);
            } elseif ($opacity >= self::VISIBLE_OPACITY) {
                $surface = null;
            }
        }

        return $surface;
    }

    /**
     * Superficie que queda al pintar sobre otra. Lo translúcido se mezcla con lo que tiene debajo; sobre una foto no se puede medir,
     * salvo que el tema le haya cambiado el color: entonces manda el velo.
     *
     * @param  list<array{0: string, 1: string}>|null  $surface
     * @return list<array{0: string, 1: string}>|null
     */
    private static function painted(mixed $original, mixed $paint, ?array $surface, float $opacity): ?array
    {
        $stops = array_map(null, self::colors($original), self::colors($paint));
        $solid = array_all($stops, fn (array $stop): bool => min(self::alpha($stop[0]), self::alpha($stop[1])) * $opacity >= 1);
        if ($solid || ($surface === null && $original !== $paint)) {
            return array_values(array_filter($stops, fn (array $stop): bool => self::alpha($stop[1]) * $opacity >= self::VISIBLE_OPACITY)) ?: $surface;
        }
        if ($surface === null) {
            return null;
        }
        $mixed = [];
        foreach ($surface as [$before, $after]) {
            foreach ($stops as [$old, $new]) {
                $pair = [self::over($old, $before, $opacity), self::over($new, $after, $opacity)];
                $mixed[implode($pair)] = $pair;
            }
        }
        $every = (int) ceil(count($mixed) / self::MAX_SURFACE);

        return array_values(array_filter(array_values($mixed), fn (int $index): bool => $index % $every === 0, ARRAY_FILTER_USE_KEY));
    }

    private static function over(string $color, string $surface, float $opacity): string
    {
        $alpha = self::alpha($color) * $opacity;

        return $alpha <= 0 ? $surface : StudioTemplatePalette::mix($surface, $color, $alpha);
    }

    /**
     * Sitúa una capa como el editor: mide desde su esquina, gira alrededor de ella y se voltea sobre su centro.
     *
     * @param  list<float>  $matrix  del sistema que la contiene
     * @return list<float>
     */
    private static function placed(array $element, array $matrix): array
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
            $corner = [$corner[0] + $down[0] * $element['height'], $corner[1] + $down[1] * $element['height']];
            $down = [-$down[0], -$down[1]];
        }

        return [...$right, ...$down, ...$corner];
    }

    /** Punto de la página que ocupa una fracción del ancho y del alto de una capa. */
    private static function at(array $layer, float $x, float $y): array
    {
        [$a, $b, $c, $d, $e, $f] = $layer['matrix'];
        [$x, $y] = [$x * $layer['new']['width'], $y * $layer['new']['height']];

        return [$a * $x + $c * $y + $e, $b * $x + $d * $y + $f];
    }

    /** @param array{0: float, 1: float} $point punto de la página */
    private static function contains(array $layer, array $point): bool
    {
        [$a, $b, $c, $d, $e, $f] = $layer['matrix'];
        [$x, $y] = [$point[0] - $e, $point[1] - $f];
        $area = $a * $d - $b * $c;
        [$x, $y] = [($d * $x - $c * $y) / $area, ($a * $y - $b * $x) / $area];

        return $x >= 0 && $x <= $layer['new']['width'] && $y >= 0 && $y <= $layer['new']['height'];
    }

    /** @return list<string> */
    private static function colors(mixed $paint): array
    {
        return is_array($paint) ? array_column($paint['stops'], 'color') : [$paint];
    }

    /** Un relleno vacío no pinta nada. */
    private static function alpha(string $color): float
    {
        return $color === '' ? 0 : hexdec(substr(StudioTemplatePalette::key($color), 7, 2)) / 255;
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
    private static function worst(string $color, array $surface): float
    {
        return min(array_map(fn (array $pair): float => StudioTemplatePalette::contrast($color, $pair[1]), $surface));
    }
}
