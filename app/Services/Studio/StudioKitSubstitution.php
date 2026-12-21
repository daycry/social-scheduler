<?php

namespace App\Services\Studio;

/** Lleva los colores y fuentes de un kit a las capas que no siguen un rol de tema: equipara lo que usa el diseño con lo que propone el kit. */
final class StudioKitSubstitution
{
    /** @var array<string, string> */
    private array $colors = [];

    /** @var array<string, string> */
    private array $fonts = [];

    private int $keptFonts = 0;

    private function __construct(private readonly array $document, private readonly array $reference, private readonly array $kit)
    {
        $this->mapColors();
        $this->mapFonts();
    }

    /** @return array{document: array, kept_fonts: int} kept_fonts cuenta los textos donde la fuente de la marca no cabe */
    public static function apply(array $document, array $reference, array $kit): array
    {
        $substitution = new self($document, $reference, $kit);
        foreach ($document['pages'] as &$page) {
            $page = $substitution->paint($page, ['background']);
            $page['elements'] = $substitution->elements($page['elements']);
        }
        unset($page);

        return ['document' => $document, 'kept_fonts' => $substitution->keptFonts];
    }

    private function mapColors(): void
    {
        $brand = $this->kit['palette'] ?? [];
        if ($brand === []) {
            return;
        }
        [$used, $texts] = $this->documentColors();
        foreach ($this->reference['palette'] ?? [] as $index => $color) {
            $key = self::key($color);
            if (isset($brand[$index]) && isset($used[$key])) {
                $this->colors[$key] = $brand[$index];
            }
        }
        // El blanco y el negro están en casi cualquier diseño: no bastan para saber que nació con el kit de referencia.
        $common = array_flip(['#ffffffff', '#000000ff']);
        if (isset($this->document['theme'])) {
            $this->colors = array_diff_key($this->colors, $common);

            return;
        }
        if (array_diff_key($this->colors, $common) !== []) {
            return;
        }
        $this->colors = [];
        $slots = $this->slots($used, $texts);
        $resolved = StudioTemplatePalette::resolve(
            [$slots['ink'], $slots['accent'] ?? $slots['ink'], $slots['paper'], $slots['pop'] ?? $slots['accent'] ?? $slots['ink']],
            $brand,
        );
        foreach ($slots as $slot => $color) {
            $this->colors[self::key($color)] = $resolved[$slot];
        }
    }

    /** @return array{0: array<string, string>, 1: array<string, string>} colores del diseño y, aparte, los de sus textos */
    private function documentColors(): array
    {
        $used = $texts = [];
        $collect = function (mixed $paint, array &$target): void {
            foreach (is_array($paint) ? array_column($paint['stops'], 'color') : [$paint] as $color) {
                if (is_string($color) && $color !== '' && ! str_ends_with(self::key($color), '00')) {
                    $target[self::key($color)] ??= $color;
                }
            }
        };
        $visit = function (array $elements) use (&$visit, &$used, &$texts, $collect): void {
            foreach ($elements as $element) {
                foreach (['fill', 'stroke'] as $property) {
                    $collect($element[$property] ?? null, $used);
                }
                foreach (self::shadows($element) as $shadow) {
                    $collect($shadow['color'], $used);
                }
                if ($element['type'] === 'text') {
                    $collect($element['fill'] ?? null, $texts);
                }
                $visit($element['elements'] ?? []);
            }
        };
        foreach ($this->document['pages'] as $page) {
            $collect($page['background'], $used);
        }
        foreach ($this->document['pages'] as $page) {
            $visit($page['elements']);
        }

        return [$used, $texts];
    }

    /** Deduce el papel de cada color: el fondo es el papel, el texto que más contrasta es la tinta y los vivos son los acentos. */
    private function slots(array $used, array $texts): array
    {
        $paper = $used === [] ? '#ffffff' : reset($used);
        $ink = null;
        foreach ($texts ?: $used as $color) {
            if ($ink === null || StudioTemplatePalette::contrast($color, $paper) > StudioTemplatePalette::contrast($ink, $paper)) {
                $ink = $color;
            }
        }
        $slots = ['paper' => $paper, 'ink' => $ink ?? '#000000'];
        $vivid = array_values(array_filter(
            array_diff_key($used, [self::key($slots['paper']) => true, self::key($slots['ink']) => true]),
            fn (string $color): bool => ! StudioTemplatePalette::isNeutral($color),
        ));

        return $slots + array_filter(['accent' => $vivid[0] ?? null, 'pop' => $vivid[1] ?? null]);
    }

    private function mapFonts(): void
    {
        $brand = $this->kit['fonts'] ?? [];
        $used = [];
        $visit = function (array $elements) use (&$visit, &$used): void {
            foreach ($elements as $element) {
                if ($element['type'] === 'text') {
                    $family = $element['fontFamily'] ?? StudioDocument::DEFAULT_FONT;
                    $used[$family] = max($used[$family] ?? 0, $element['fontSize'] ?? StudioDocument::DEFAULT_FONT_SIZE);
                }
                $visit($element['elements'] ?? []);
            }
        };
        foreach ($this->document['pages'] as $page) {
            $visit($page['elements']);
        }
        $originals = $this->reference['fonts'] ?? [];
        if (array_intersect($originals, array_keys($used)) === []) {
            if (isset($this->document['theme'])) {
                return;
            }
            // Sin referencia útil, la fuente de los titulares es la del texto más grande.
            arsort($used);
            $originals = array_keys($used);
        }
        foreach ($originals as $index => $family) {
            if (isset($brand[$index])) {
                $this->fonts[$family] = $brand[$index];
            }
        }
    }

    private function elements(array $elements): array
    {
        return array_map(function (array $element): array {
            $element = $this->font($this->paint($element, ['fill', 'stroke']));
            if (isset($element['shadow'])) {
                $element['shadow'] = array_is_list($element['shadow'])
                    ? array_map(fn (array $shadow, int $index): array => $this->shadow($element, $shadow, "shadow.$index.color"), $element['shadow'], array_keys($element['shadow']))
                    : $this->shadow($element, $element['shadow'], 'shadow.color');
            }
            if ($element['type'] === 'group') {
                $element['elements'] = $this->elements($element['elements']);
            }

            return $element;
        }, $elements);
    }

    private function paint(array $node, array $properties): array
    {
        foreach ($properties as $property) {
            $paint = $node[$property] ?? null;
            if (is_string($paint)) {
                $node[$property] = $this->color($node, $property, $paint);
            } elseif (is_array($paint)) {
                foreach ($paint['stops'] as $index => $stop) {
                    $node[$property]['stops'][$index]['color'] = $this->color($node, "$property.stops.$index.color", $stop['color']);
                }
            }
        }

        return $node;
    }

    private function shadow(array $element, array $shadow, string $path): array
    {
        return array_replace($shadow, ['color' => $this->color($element, $path, $shadow['color'])]);
    }

    private function color(array $node, string $path, string $color): string
    {
        return StudioTemplateTheme::follows($node, $path) ? $color : ($this->colors[self::key($color)] ?? $color);
    }

    private function font(array $element): array
    {
        $family = $element['fontFamily'] ?? StudioDocument::DEFAULT_FONT;
        $brand = $this->fonts[$family] ?? null;
        if ($element['type'] !== 'text' || $brand === null || StudioTemplateTheme::follows($element, 'font')) {
            return $element;
        }
        $font = ['weight' => $element['fontWeight'] ?? 400, 'style' => $element['fontStyle'] ?? 'normal'];
        $size = StudioTextFit::size(
            $element['text'],
            $element['width'],
            ['family' => $family] + $font,
            ['family' => $brand] + $font,
            $element['fontSize'] ?? StudioDocument::DEFAULT_FONT_SIZE,
            $element['charSpacing'] ?? 0,
        );
        if ($size === null) {
            $this->keptFonts++;

            return $element;
        }
        unset($element['font_id']);

        return array_replace($element, ['fontFamily' => $brand, 'fontSize' => $size]);
    }

    /** @return list<array> */
    private static function shadows(array $element): array
    {
        $shadow = $element['shadow'] ?? [];

        return $shadow === [] || array_is_list($shadow) ? $shadow : [$shadow];
    }

    private static function key(string $color): string
    {
        $digits = strtolower(StudioTemplatePalette::expanded($color));

        return '#'.(strlen($digits) === 6 ? $digits.'ff' : $digits);
    }
}
