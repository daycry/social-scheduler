<?php

namespace App\Services\Studio;

/**
 * Aplica el kit de la marca sobre los roles de tema que cada página y cada capa llevan consigo.
 * El editor usa las mismas reglas en template-catalog/theme.js.
 */
final class StudioTemplateTheme
{
    private const MIX_STEPS = 20;

    private int $keptFonts = 0;

    private function __construct(private readonly array $palette, private readonly array $fonts, private readonly array $activeFamilies) {}

    /** @return array{document: array, kept_fonts: int} kept_fonts cuenta los textos donde la fuente de la marca no cabe */
    public static function apply(array $document, array $kit, array $activeFamilies = []): array
    {
        $theme = new self(
            StudioTemplatePalette::resolve($document['theme']['palette'], $kit['palette'] ?? [], $document['theme']['darkPaper'] ?? null),
            $kit['fonts'] ?? [],
            array_fill_keys($activeFamilies, true),
        );
        foreach ($document['pages'] as &$page) {
            $page = $theme->colors($page);
            $page['elements'] = $theme->elements($page['elements']);
        }
        unset($page);

        return ['document' => $document, 'kept_fonts' => $theme->keptFonts];
    }

    /** Una capa retocada a mano ya no tiene el valor que puso el tema y conserva su color. */
    public static function follows(array $node, string $path): bool
    {
        $role = $node['theme'][$path] ?? null;
        if ($role === null) {
            return false;
        }

        return $path === 'font' ? ($node['fontFamily'] ?? StudioDocument::DEFAULT_FONT) === $role['value']['family'] : data_get($node, $path) === $role['value'];
    }

    private function elements(array $elements): array
    {
        return array_map(function (array $element): array {
            $element = $this->font($this->colors($element));
            if ($element['type'] === 'group') {
                $element['elements'] = $this->elements($element['elements']);
            }

            return $element;
        }, $elements);
    }

    private function colors(array $node): array
    {
        foreach ($node['theme'] ?? [] as $path => $role) {
            if ($path !== 'font' && self::follows($node, $path)) {
                $color = $this->color($role);
                data_set($node, $path, $color);
                $node['theme'][$path]['value'] = $color;
            }
        }

        return $node;
    }

    private function color(array $role): string
    {
        $slot = $role['slot'] ?? null;
        $color = $slot === null ? $role['color'] : $this->palette[$slot];
        if (isset($role['on'])) {
            $color = $this->legible($color, $this->palette[$role['on']] ?? $role['on'], $role['min'], $slot);
        }

        return isset($role['alpha']) ? '#'.substr(StudioTemplatePalette::expanded($color), 0, 6).$role['alpha'] : $color;
    }

    /** Conserva el color si se distingue de su fondo. Los vivos se aclaran u oscurecen; la tinta cambia por otro color de la paleta. */
    private function legible(string $color, string $surface, int|float $minimum, ?string $slot): string
    {
        $reads = fn (string $candidate): bool => StudioTemplatePalette::contrast($candidate, $surface) >= $minimum;
        if ($reads($color)) {
            return $color;
        }
        $target = StudioTemplatePalette::extreme($surface);
        if ($slot === 'accent' || $slot === 'pop') {
            for ($step = 1; $step < self::MIX_STEPS; $step++) {
                $shade = StudioTemplatePalette::mix($color, $target, $step / self::MIX_STEPS);
                if ($reads($shade)) {
                    return $shade;
                }
            }

            return $target;
        }

        return array_find([$this->palette['ink'], $this->palette['paper']], $reads) ?? $target;
    }

    private function font(array $element): array
    {
        if (! self::follows($element, 'font')) {
            return $element;
        }
        $role = $element['theme']['font'];
        $current = [
            'family' => $element['fontFamily'] ?? StudioDocument::DEFAULT_FONT,
            'weight' => $element['fontWeight'] ?? StudioDocument::DEFAULT_FONT_WEIGHT,
            'size' => $element['fontSize'] ?? StudioDocument::DEFAULT_FONT_SIZE,
        ];
        foreach (['size', 'weight'] as $property) {
            if ($current[$property] != $role['value'][$property]) {
                $role[$property] = $current[$property];
            }
        }

        $style = $element['fontStyle'] ?? 'normal';
        // La fuente propia puede no tener el grosor que la plantilla pide a la de la marca.
        $own = $current['family'] === $role['family'] ? $current['weight'] : self::nearestWeight($role['weight'], StudioFontLibrary::find($role['family'])['weights'] ?? []);
        $next = ['family' => $role['family'], 'weight' => $own, 'size' => $role['size']];
        $brand = $this->brandFont($role['role']);
        if ($brand !== null && $brand['family'] !== $role['family']) {
            $weight = self::nearestWeight($role['weight'], $brand['weights']);
            $size = StudioTextFit::size(
                $element['text'],
                $element['width'],
                $next + ['style' => $style],
                ['family' => $brand['family'], 'weight' => $weight, 'style' => $style],
                $role['size'],
                $element['charSpacing'] ?? 0,
            );
            if ($size === null) {
                $this->keptFonts++;
            } else {
                $next = ['family' => $brand['family'], 'weight' => $weight, 'size' => $size];
            }
        }
        if ($next['family'] !== $current['family']) {
            unset($element['font_id']);
        }
        ['family' => $element['fontFamily'], 'weight' => $element['fontWeight'], 'size' => $element['fontSize']] = $next;
        $element['theme']['font'] = array_replace($role, ['value' => $next]);

        return $element;
    }

    /** @param list<int> $weights de menor a mayor; vacío si no se conocen */
    private static function nearestWeight(int|float $weight, array $weights): int|float
    {
        return $weights === [] ? $weight : min($weights[array_key_last($weights)], max($weights[0], $weight));
    }

    /** @return array{family: string, weights: list<int>}|null */
    private function brandFont(string $role): ?array
    {
        $candidate = $role === 'display' ? ($this->fonts[0] ?? null) : ($this->fonts[1] ?? $this->fonts[0] ?? null);
        if (! StudioDocument::validFont($candidate) || str_contains($candidate, ',')) {
            return null;
        }
        $bundled = StudioFontLibrary::find($candidate);
        if ($bundled !== null) {
            return ['family' => $bundled['family'], 'weights' => $bundled['weights']];
        }

        return isset($this->activeFamilies[$candidate]) ? ['family' => $candidate, 'weights' => [100, 900]] : null;
    }
}
