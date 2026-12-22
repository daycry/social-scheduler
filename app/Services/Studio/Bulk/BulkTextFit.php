<?php

namespace App\Services\Studio\Bulk;

use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioTextFit;

/**
 * Reduce los textos que un lote alarga hasta que quepan en su hueco: su caja y, por debajo, lo que haya libre hasta la siguiente capa o
 * hasta el borde de la página. Los huecos se miden una vez en el diseño de partida, antes de cambiar nada.
 */
final readonly class BulkTextFit
{
    private const DEFAULT_LINE_HEIGHT = 1.2;

    /** Arial es la fuente del sistema y sus letras no están medidas. Las de Montserrat ocupan entre lo mismo y un 13 % más. */
    private const ARIAL_LIKE = 'Montserrat';

    /** @var array<string, array{text: string, width: float, height: float, font: array, size: int|float, lineHeight: int|float, spacing: int|float}> hueco de cada texto por id */
    private array $rooms;

    public function __construct(array $document)
    {
        $rooms = [];
        foreach ($document['pages'] as $page) {
            $layers = $this->layers($page['elements']);
            foreach ($layers as $layer) {
                if ($layer['element']['type'] === 'text') {
                    $rooms[$layer['element']['id']] = $this->room($layer, $layers, $document['height']);
                }
            }
        }
        $this->rooms = $rooms;
    }

    /** @return array{array, list<string>} el documento con los textos ajustados y los ids de los que no caben ni en el tamaño mínimo */
    public function apply(array $document): array
    {
        $overflow = [];
        $walk = function (array $elements) use (&$walk, &$overflow): array {
            foreach ($elements as &$element) {
                if ($element['type'] === 'group') {
                    $element['elements'] = $walk($element['elements']);
                }
                $room = $this->rooms[$element['id']] ?? null;
                if ($room === null || $room['text'] === $element['text']) {
                    continue;
                }
                [$size, $fits] = StudioTextFit::within($element['text'], $room['width'], $room['height'], $room['font'], $room['size'], $room['lineHeight'], $room['spacing']);
                if ($size !== $room['size']) {
                    $element['fontSize'] = $size;
                }
                if (! $fits) {
                    $overflow[] = $element['id'];
                }
            }

            return $elements;
        };
        foreach ($document['pages'] as &$page) {
            $page['elements'] = $walk($page['elements']);
        }

        return [$document, $overflow];
    }

    /**
     * Capas visibles con la caja que ocupan en la página. Las de un grupo girado o deformado cuentan como una sola.
     *
     * @return list<array{element: array, left: float, top: float, right: float, bottom: float, scale: ?float}> `scale` vertical, o null si el texto no crece hacia abajo
     */
    private function layers(array $elements, float $x = 0, float $y = 0, float $scaleX = 1, float $scaleY = 1, bool $plain = true): array
    {
        $layers = [];
        foreach ($elements as $element) {
            if (! ($element['visible'] ?? true)) {
                continue;
            }
            $left = $x + $element['x'] * $scaleX;
            $top = $y + $element['y'] * $scaleY;
            $ownX = $scaleX * ($element['scaleX'] ?? 1);
            $ownY = $scaleY * ($element['scaleY'] ?? 1);
            $straight = $plain && ($element['rotation'] ?? 0) == 0 && ($element['skewX'] ?? 0) == 0 && ($element['skewY'] ?? 0) == 0;
            if ($element['type'] === 'group') {
                $inner = $straight && ! ($element['flipX'] ?? false) && ! ($element['flipY'] ?? false);
                $children = $this->layers($element['elements'], $left, $top, $ownX, $ownY, $inner);
                // De un grupo girado solo interesan sus textos, que se quedan en su propia caja; para los demás es un único obstáculo.
                $layers = [...$layers, ...($inner ? $children : array_values(array_filter($children, fn (array $child) => $child['element']['type'] === 'text')))];
                if ($inner) {
                    continue;
                }
            }
            $angle = deg2rad($element['rotation'] ?? 0);
            $width = $element['width'] * $ownX;
            $height = $element['height'] * $ownY;
            $across = [0, $width * cos($angle), -$height * sin($angle), $width * cos($angle) - $height * sin($angle)];
            $down = [0, $width * sin($angle), $height * cos($angle), $width * sin($angle) + $height * cos($angle)];
            $layers[] = ['element' => $element, 'left' => $left + min($across), 'top' => $top + min($down), 'right' => $left + max($across), 'bottom' => $top + max($down),
                'scale' => $straight && ! isset($element['perspective']) ? $ownY : null];
        }

        return $layers;
    }

    private function room(array $layer, array $layers, int|float $pageHeight): array
    {
        $element = $layer['element'];
        $size = $element['fontSize'] ?? StudioDocument::DEFAULT_FONT_SIZE;
        $spacing = $element['charSpacing'] ?? 0;
        $lineHeight = $element['lineHeight'] ?? self::DEFAULT_LINE_HEIGHT;
        $family = $element['fontFamily'] ?? StudioDocument::DEFAULT_FONT;
        $font = ['family' => $family === StudioDocument::DEFAULT_FONT ? self::ARIAL_LIKE : $family, 'weight' => $element['fontWeight'] ?? 400, 'style' => $element['fontStyle'] ?? 'normal'];
        $width = max($element['width'], StudioTextFit::longest($element['text'], $font, $size, $spacing));
        // La medida es prudente y puede contar líneas de más; la caja guardada por el editor tiene la altura que se ve.
        $height = min(StudioTextFit::height(StudioTextFit::lines($element['text'], $width, $font, $size, $spacing), $size, $lineHeight), max($element['height'], StudioTextFit::height(1, $size, $lineHeight)));
        if ($layer['scale'] !== null) {
            // Media letra de margen: la caja de una línea incluye aire, y la capa siguiente suele empezar un poco dentro de él.
            $edge = $layer['top'] + ($height - $size / 2) * $layer['scale'];
            $below = array_column(array_filter($layers, fn (array $other) => $other['top'] >= $edge && $other['left'] < $layer['right'] && $other['right'] > $layer['left'] && $other['element']['id'] !== $element['id']), 'top');
            $height = max($height, (min([$pageHeight, ...$below]) - $layer['top']) / $layer['scale']);
        }

        return compact('width', 'height', 'font', 'size', 'lineHeight', 'spacing') + ['text' => $element['text']];
    }
}
