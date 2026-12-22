<?php

namespace App\Services\Studio;

/** Lleva los colores y fuentes de un kit a las capas que no siguen un rol de tema: equipara lo que usa el diseño con lo que propone el kit. */
final class StudioKitSubstitution
{
    /** Orden de las funciones en `kit.roles` y en `theme.palette`. */
    private const ROLES = ['ink', 'accent', 'paper', 'pop'];

    /** @var array<string, string> */
    private array $colors = [];

    /** @var array<string, string> */
    private array $fonts = [];

    private ?StudioDataIdentity $data = null;

    private int $keptFonts = 0;

    /** @var array{palette: list<string>, roles: list<string>, deduced: bool}|null kit que recordará el documento */
    private ?array $applied = null;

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
        if ($substitution->applied !== null) {
            $document['kit'] = $substitution->applied;
        }

        return ['document' => $document, 'kept_fonts' => $substitution->keptFonts];
    }

    private function mapColors(): void
    {
        $brand = $this->kit['palette'] ?? [];
        if ($brand === []) {
            return;
        }
        $applied = $this->document['kit'] ?? null;
        $previous = $applied['palette'] ?? $this->reference['palette'] ?? [];
        [$used, $texts] = $this->documentColors();
        $slots = $applied['deduced'] ?? false ? array_combine(self::ROLES, $applied['roles']) : $this->slots($used, $texts);
        $followed = array_flip(array_map(StudioTemplatePalette::key(...), $previous));
        // El blanco y el negro están en casi cualquier diseño: no bastan para saber que nació con el kit de referencia.
        $own = fn (array $colors): array => array_diff_key(array_intersect_key($colors, $used), array_flip(StudioTemplatePalette::COMMON));
        // Nadie eligió el orden de la paleta de muestra: sus colores son el acento, la tinta y el papel del editor.
        $sample = $previous === StudioService::SAMPLE_KIT['palette'];
        $equivalents = $sample ? [] : self::pairs($previous, $brand);
        $branded = match ($applied['deduced'] ?? null) {
            true => isset($followed[StudioTemplatePalette::key($slots['accent'])]),
            false => true,
            null => $sample || $own($followed) !== [],
        };
        $current = match (true) {
            $applied !== null => StudioTemplatePalette::withSurfaces(...$applied['roles']),
            $previous !== [] => $this->palette($previous, $slots, $branded),
            default => null,
        };
        $same = $applied !== null && StudioDocument::equals($previous, $brand);
        $resolved = $same ? $current : $this->palette($brand, array_map(fn (string $color): string => $equivalents[StudioTemplatePalette::key($color)] ?? $color, $slots), $branded);
        if ($sample) {
            $equivalents = self::pairs($previous, [$resolved['accent'], $resolved['ink'], $resolved['paper']]);
        }
        $this->data = $same
            ? new StudioDataIdentity([], $resolved, $brand, reapplied: true)
            : new StudioDataIdentity($equivalents, $resolved, $brand, $current === null ? null : new StudioDataIdentity([], $current, $previous));
        $deduced = $applied['deduced'] ?? (! isset($this->document['theme']) && ($sample || ! $branded));
        $this->applied = ['palette' => $brand, 'roles' => array_map(fn (string $role): string => $resolved[$role], self::ROLES), 'deduced' => $deduced];
        if ($same) {
            return;
        }
        if (isset($this->document['theme'])) {
            $this->colors = $own($equivalents);

            return;
        }
        $functions = [];
        foreach (self::ROLES as $role) {
            if (isset($slots[$role]) && ($deduced || isset($followed[StudioTemplatePalette::key($slots[$role])]))) {
                $functions[StudioTemplatePalette::key($slots[$role])] ??= StudioTemplatePalette::withOpacityOf($resolved[$role], $slots[$role]);
            }
        }
        // De los demás colores de la marca anterior sin equivalente en la nueva, los vivos pasan a ser el acento y los neutros que se leen sobre el papel, la tinta.
        $rest = array_map(fn (string $color): string => StudioTemplatePalette::withOpacityOf(match (true) {
            ! StudioTemplatePalette::isNeutral($color) => $resolved['accent'],
            StudioTemplatePalette::contrast($color, $slots['paper']) >= StudioTemplatePalette::TEXT_MINIMUM => $resolved['ink'],
            default => $color,
        }, $color), array_intersect_key($used, $followed));
        $positions = array_intersect_key($equivalents, $used);
        if ($deduced || $own($positions) === []) {
            $this->colors = $functions + ($deduced ? $positions : []) + $rest;

            return;
        }
        // Manda la posición en la paleta. Un color de la marca anterior sin ella se queda, salvo un vivo cuando el kit nuevo tiene un acento distinto de la tinta.
        $accents = array_diff(array_map(StudioTemplatePalette::key(...), $brand), [StudioTemplatePalette::key($resolved['ink'])]);
        $this->colors = $positions + array_filter(
            $functions + $rest,
            fn (string $target, string $color): bool => ! StudioTemplatePalette::isNeutral($color) && in_array(StudioTemplatePalette::key(StudioTemplatePalette::withOpacityOf($target, '#000000')), $accents, true),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * Función de cada color de un kit en este diseño. Donde el kit no tiene uno apto valen los del diseño, salvo que sigan a otra marca:
     * entonces el acento es otro color del propio kit que se lea sobre el papel o, si no hay, la tinta.
     *
     * @param  array<string, string>  $slots
     */
    private function palette(array $colors, array $slots, bool $branded): array
    {
        $theme = $this->document['theme'] ?? null;
        if ($theme !== null) {
            return $this->onPage(StudioTemplatePalette::resolve($theme['palette'], $colors, $theme['darkPaper'] ?? null));
        }
        // La opacidad es de la capa donde está cada color, no de su función.
        $slots = array_map(fn (string $color): string => StudioTemplatePalette::withOpacityOf($color, '#000000'), $slots);
        ['ink' => $ink, 'paper' => $paper] = $slots;
        $accent = $branded ? $ink : $slots['accent'] ?? $ink;
        $palette = StudioTemplatePalette::resolve([$ink, $accent, $paper, $slots['pop'] ?? $accent], $colors);
        if ($branded && $palette['accent'] === $palette['ink']) {
            $own = array_find($colors, fn (string $color): bool => ! StudioTemplatePalette::isTransparent($color) && $color !== $palette['ink'] && StudioTemplatePalette::contrast($color, $palette['paper']) >= 3);
            $palette = StudioTemplatePalette::resolve([$ink, $own ?? $ink, $paper, $own ?? $ink], $colors);
        }

        return $this->onPage($palette);
    }

    /**
     * Si un color se repite manda su primera posición.
     *
     * @return array<string, string> color de origen en la forma `StudioTemplatePalette::key` => color de destino
     */
    private static function pairs(array $from, array $to): array
    {
        $pairs = [];
        foreach (array_intersect_key($from, $to) as $index => $color) {
            $pairs[StudioTemplatePalette::key($color)] ??= $to[$index];
        }

        return $pairs;
    }

    /** Una página transparente se ve sobre blanco: con una marca de fondo oscuro, la tinta es su color oscuro. */
    private function onPage(array $palette): array
    {
        $transparent = array_all($this->document['pages'], fn (array $page): bool => is_string($page['background']) && StudioTemplatePalette::isTransparent($page['background']));

        return $transparent && StudioTemplatePalette::luminance($palette['paper']) < StudioTemplatePalette::luminance($palette['ink'])
            ? array_replace($palette, ['ink' => $palette['paper'], 'paper' => $palette['ink']])
            : $palette;
    }

    /** @return array{0: array<string, string>, 1: array<string, string>} colores del diseño y, aparte, los de sus textos */
    private function documentColors(): array
    {
        $used = $texts = [];
        $collect = function (mixed $paint, array &$target): void {
            foreach (is_array($paint) ? array_column($paint['stops'], 'color') : [$paint] as $color) {
                if (is_string($color) && $color !== '' && ! StudioTemplatePalette::isTransparent($color)) {
                    $target[StudioTemplatePalette::key($color)] ??= $color;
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
        if ($used === []) {
            $collect('#ffffff', $used);
        }
        foreach ($this->document['pages'] as $page) {
            $visit($page['elements']);
        }

        return [$used, $texts];
    }

    /** Deduce el papel de cada color: el fondo es el papel, el texto (o, sin textos, el neutro) que más contrasta es la tinta y los vivos son los acentos. */
    private function slots(array $used, array $texts): array
    {
        $paper = reset($used);
        $ink = null;
        foreach (array_diff_key($texts ?: array_filter($used, StudioTemplatePalette::isNeutral(...)), [StudioTemplatePalette::key($paper) => true]) as $color) {
            if ($ink === null || StudioTemplatePalette::contrast($color, $paper) > StudioTemplatePalette::contrast($ink, $paper)) {
                $ink = $color;
            }
        }
        $slots = ['paper' => $paper, 'ink' => $ink ?? StudioTemplatePalette::extreme($paper)];
        $vivid = array_values(array_filter(
            array_diff_key($used, [StudioTemplatePalette::key($slots['paper']) => true, StudioTemplatePalette::key($slots['ink']) => true]),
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
            if ($element['type'] === 'table') {
                $element['table'] = $this->data?->table($element['table']) ?? $element['table'];
            }
            if ($element['type'] === 'chart') {
                $element['chart'] = $this->chartFont($this->data?->chart($element['chart']) ?? $element['chart']);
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
        return StudioTemplateTheme::follows($node, $path) ? $color : ($this->colors[StudioTemplatePalette::key($color)] ?? $color);
    }

    private function font(array $element): array
    {
        $family = $element['fontFamily'] ?? StudioDocument::DEFAULT_FONT;
        $brand = $this->fonts[$family] ?? null;
        if ($element['type'] !== 'text' || $brand === null || StudioTemplateTheme::follows($element, 'font')) {
            return $element;
        }
        $font = ['weight' => $element['fontWeight'] ?? StudioDocument::DEFAULT_FONT_WEIGHT, 'style' => $element['fontStyle'] ?? 'normal'];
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

    /** El gráfico reparte sus textos al dibujarse, así que no hace falta comprobar que la fuente quepa. */
    private function chartFont(array $chart): array
    {
        $brand = $this->kit['fonts'] ?? [];
        $family = $chart['style']['fontFamily'] ?? 'Arial';
        $target = $this->fonts[$family] ?? (in_array($family, $brand, true) ? $family : $brand[1] ?? $brand[0] ?? $family);
        if ($target === $family) {
            return $chart;
        }
        $chart['style'] = array_replace(array_diff_key($chart['style'] ?? [], ['font_id' => true]), ['fontFamily' => $target]);

        return $chart;
    }

    /** @return list<array> */
    private static function shadows(array $element): array
    {
        $shadow = $element['shadow'] ?? [];

        return $shadow === [] || array_is_list($shadow) ? $shadow : [$shadow];
    }
}
