<?php

namespace App\Services\Studio;

/**
 * Colores que puede haber en cada punto de una página con las capas pintadas hasta el momento, de abajo arriba.
 * Una superficie es una lista de pares [antes, después] de cambiar los colores del diseño, o null sobre una foto o un vídeo.
 * Mientras se mezclan, los colores son enteros 0xRRGGBB: una página con muchas capas translúcidas pide cientos de miles de mezclas.
 */
final class StudioPageSurface
{
    public const MEDIA = ['image', 'video'];

    public const FIGURES = ['rect', 'ellipse', 'triangle', 'path'];

    /** Una capa más transparente es un adorno que no necesita contraste, y una foto así no llega a tapar lo que hay debajo. */
    public const VISIBLE_OPACITY = 0.5;

    /** Varios degradados translúcidos superpuestos multiplican los colores posibles. */
    private const MAX_COLORS = 32;

    /** @var list<array{layer: array, bands: list<array{bottom: float, paint: ?array}>}> */
    private array $painted = [];

    /** @var list<array{0: string, 1: ?list<array{0: int, 1: int}>}> superficies de la última consulta, de abajo arriba: dos capas seguidas suelen compartir casi todas */
    private array $last = [];

    /** @param list<array{0: int, 1: int}> $background */
    private function __construct(private readonly array $background) {}

    /** Una página transparente se ve sobre blanco. */
    public static function of(mixed $original, mixed $background): self
    {
        return new self(self::over(self::paint($original, $background, 1), [[0xFFFFFF, 0xFFFFFF]]));
    }

    /** @param array{old: array, new: array, matrix: list<float>, height: float, opacity: float} $layer */
    public function add(array $layer): void
    {
        $bands = self::bands($layer);
        if ($bands !== []) {
            $this->painted[] = ['layer' => $layer, 'bands' => $bands];
        }
    }

    /**
     * @param  array{0: float, 1: float}  $point
     * @return list<array{0: string, 1: string}>|null
     */
    public function at(array $point): ?array
    {
        $path = [];
        foreach ($this->under($point) as $key => $paint) {
            $path[] = [$key, $paint];
            if ($paint === null || $paint['solid']) {
                break;
            }
        }
        $surface = $this->background;
        $shared = true;
        foreach (array_reverse($path) as $depth => [$key, $paint]) {
            $shared = $shared && ($this->last[$depth][0] ?? null) === $key;
            if (! $shared) {
                array_splice($this->last, $depth, null, [[$key, $paint === null ? null : self::over($paint, $surface)]]);
            }
            $surface = $this->last[$depth][1];
        }

        return self::hex($surface);
    }

    /** @param array{0: float, 1: float} $point */
    public function onMedia(array $point): bool
    {
        // Casi ningún punto tiene una foto debajo: se descarta sin recorrer las demás capas.
        if (! array_any($this->painted, fn (array $painted): bool => $painted['bands'][0]['paint'] === null && self::contains($painted['layer'], $point))) {
            return false;
        }
        foreach ($this->under($point) as $paint) {
            if ($paint === null || $paint['covers']) {
                return $paint === null;
            }
        }

        return false;
    }

    /**
     * Superficie que queda al pintar un relleno sobre otra.
     *
     * @param  list<array{0: string, 1: string}>|null  $surface
     * @return list<array{0: string, 1: string}>|null
     */
    public static function painted(mixed $original, mixed $paint, ?array $surface): ?array
    {
        return self::hex(self::over(self::paint($original, $paint, 1), $surface === null ? null : array_map(fn (array $pair): array => array_map(fn (string $color): int => self::channels($color)[0], $pair), $surface)));
    }

    /** @param array{0: float, 1: float} $point punto de la página */
    public static function contains(array $layer, array $point): bool
    {
        return self::depth($layer, $point) !== null;
    }

    /** Punto de la página que ocupa una fracción del ancho y del alto de una capa. */
    public static function point(array $layer, float $x, float $y): array
    {
        [$a, $b, $c, $d, $e, $f] = $layer['matrix'];
        [$x, $y] = [$x * $layer['new']['width'], $y * $layer['height']];

        return [$a * $x + $c * $y + $e, $b * $x + $d * $y + $f];
    }

    /** @return list<string> */
    public static function colors(mixed $paint): array
    {
        return is_array($paint) ? array_column($paint['stops'], 'color') : [$paint];
    }

    /** Un relleno vacío no pinta nada. */
    public static function alpha(string $color): float
    {
        return $color === '' ? 0 : hexdec(substr(StudioTemplatePalette::key($color), 7, 2)) / 255;
    }

    /**
     * Lo que hay pintado en un punto, de arriba abajo; null es una foto o un vídeo.
     *
     * @return iterable<string, ?array>
     */
    private function under(array $point): iterable
    {
        foreach (array_reverse($this->painted, true) as $index => ['layer' => $layer, 'bands' => $bands]) {
            $y = self::depth($layer, $point);
            $band = $y === null ? null : array_find_key($bands, fn (array $band): bool => $y <= $band['bottom']);
            if ($band !== null) {
                yield "$index.$band" => $bands[$band]['paint'];
            }
        }
    }

    /** Franjas de una capa con su relleno, de arriba abajo. Una tabla tiene la cabecera y las celdas; las demás son de una pieza. */
    private static function bands(array $layer): array
    {
        ['old' => $original, 'new' => $element, 'height' => $height, 'opacity' => $opacity] = $layer;
        $band = fn (mixed $old, mixed $new, float $bottom): array => ['bottom' => $bottom, 'paint' => self::paint($old, $new, $opacity)];
        if (in_array($element['type'], self::MEDIA, true)) {
            return $opacity >= self::VISIBLE_OPACITY ? [['bottom' => $height, 'paint' => null]] : [];
        }
        if (in_array($element['type'], self::FIGURES, true)) {
            return [$band($original['fill'] ?? '', $element['fill'] ?? '', $height)];
        }
        if ($element['type'] === 'chart') {
            return [$band(...array_map(fn (array $node): string => $node['chart']['style']['background'] ?? StudioDataIdentity::CHART['background'], [$original, $element]), bottom: $height)];
        }
        if ($element['type'] !== 'table') {
            return [];
        }
        $fill = fn (string $property, float $bottom): array => $band($original['table'][$property] ?? StudioDataIdentity::TABLE[$property], $element['table'][$property] ?? StudioDataIdentity::TABLE[$property], $bottom);

        return [
            ...(StudioTableLayout::hasHeader($element['table']) ? [$fill('headerFill', StudioTableLayout::rowHeights($element['table'], $element['width'])[0])] : []),
            $fill('cellFill', $height),
        ];
    }

    /** @return array{stops: list<array>, solid: bool, covers: bool} cada parada, con el color y la opacidad de antes y de después; `covers` indica que sobre una foto manda este relleno */
    private static function paint(mixed $original, mixed $paint, float $opacity): array
    {
        $stops = array_map(fn (string $old, string $new): array => [...self::channels($old, $opacity), ...self::channels($new, $opacity)], self::colors($original), self::colors($paint));
        $solid = array_all($stops, fn (array $stop): bool => min($stop[1], $stop[3]) >= 1);

        return ['stops' => $stops, 'solid' => $solid, 'covers' => $solid || ($original !== $paint && self::visible($stops) !== [])];
    }

    /** @return array{0: int, 1: float} color y opacidad */
    private static function channels(string $color, float $opacity = 1): array
    {
        return [$color === '' ? 0 : hexdec(substr(StudioTemplatePalette::key($color), 1, 6)), self::alpha($color) * $opacity];
    }

    /** @return list<array{0: int, 1: int}> colores de las paradas que se ven */
    private static function visible(array $stops): array
    {
        return array_values(array_map(fn (array $stop): array => [$stop[0], $stop[2]], array_filter($stops, fn (array $stop): bool => $stop[3] >= self::VISIBLE_OPACITY)));
    }

    /**
     * Lo translúcido se mezcla con lo que tiene debajo. Sobre una foto no se puede medir, salvo que el tema le haya cambiado el color: entonces manda el velo.
     *
     * @param  list<array{0: int, 1: int}>|null  $surface
     * @return list<array{0: int, 1: int}>|null
     */
    private static function over(array $paint, ?array $surface): ?array
    {
        ['stops' => $stops, 'solid' => $solid, 'covers' => $covers] = $paint;
        if ($solid || $surface === null) {
            return $covers ? self::visible($stops) : null;
        }
        $mixed = [];
        foreach ($surface as [$before, $after]) {
            foreach ($stops as [$old, $oldAlpha, $new, $newAlpha]) {
                $pair = [self::mix($before, $old, $oldAlpha), self::mix($after, $new, $newAlpha)];
                $mixed[$pair[0] << 24 | $pair[1]] = $pair;
            }
        }

        return self::sample(array_values($mixed));
    }

    /** Da lo mismo que `StudioTemplatePalette::mix`. */
    private static function mix(int $from, int $to, float $amount): int
    {
        $rest = 1 - $amount;

        return (int) (($from >> 16) * $rest + ($to >> 16) * $amount + 0.5) << 16
            | (int) (($from >> 8 & 0xFF) * $rest + ($to >> 8 & 0xFF) * $amount + 0.5) << 8
            | (int) (($from & 0xFF) * $rest + ($to & 0xFF) * $amount + 0.5);
    }

    /** Reparte la muestra entre los colores más oscuros y los más claros, con los dos extremos. */
    private static function sample(array $pairs): array
    {
        if (count($pairs) <= self::MAX_COLORS) {
            return $pairs;
        }
        $light = array_map(fn (array $pair): int => ($pair[1] >> 16) * 213 + ($pair[1] >> 8 & 0xFF) * 715 + ($pair[1] & 0xFF) * 72, $pairs);
        array_multisort($light, $pairs);

        return array_map(fn (int $index): array => $pairs[intdiv($index * (count($pairs) - 1), self::MAX_COLORS - 1)], range(0, self::MAX_COLORS - 1));
    }

    /**
     * @param  list<array{0: int, 1: int}>|null  $surface
     * @return list<array{0: string, 1: string}>|null
     */
    private static function hex(?array $surface): ?array
    {
        return $surface === null ? null : array_map(fn (array $pair): array => [sprintf('#%06x', $pair[0]), sprintf('#%06x', $pair[1])], $surface);
    }

    /** Distancia de un punto de la página al borde superior de una capa, medida en ella, o null si queda fuera. */
    private static function depth(array $layer, array $point): ?float
    {
        [$a, $b, $c, $d, $e, $f] = $layer['matrix'];
        [$x, $y] = [$point[0] - $e, $point[1] - $f];
        $area = $a * $d - $b * $c;
        [$x, $y] = [($d * $x - $c * $y) / $area, ($a * $y - $b * $x) / $area];

        return $x >= 0 && $x <= $layer['new']['width'] && $y >= 0 && $y <= $layer['height'] ? $y : null;
    }
}
