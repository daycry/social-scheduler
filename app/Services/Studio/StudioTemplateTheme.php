<?php

namespace App\Services\Studio;

/** Evaluates only the bindings emitted with the Studio catalog. */
final class StudioTemplateTheme
{
    public function apply(array $document, array $reference, array $kit, array $activeFamilies = []): array
    {
        $theme = [
            'palette' => StudioTemplatePalette::resolve($reference['palette'], $kit['palette'] ?? [], $reference['darkPaper'] ?? null),
            'fonts' => $reference['fonts'],
            'brandFonts' => $kit['fonts'] ?? [],
            'activeFamilies' => array_fill_keys($activeFamilies, true),
        ];
        foreach ($reference['bindings'] as ['path' => $path, 'expression' => $expression]) {
            data_set($document, $path, $this->resolve($expression, $theme));
        }

        return $document;
    }

    private function resolve(array|string $expression, array $theme): string
    {
        if (is_string($expression)) {
            return $expression;
        }
        if (isset($expression['slot'])) {
            return $theme['palette'][$expression['slot']];
        }
        if (isset($expression['alpha'])) {
            return '#'.StudioTemplatePalette::expanded($this->resolve($expression['alpha'], $theme)).$expression['opacity'];
        }
        if (isset($expression['readable'])) {
            ['surface' => $surface, 'color' => $color] = $expression['readable'];

            return $this->readableInk($this->resolve($surface, $theme), $this->resolve($color, $theme));
        }

        $role = $expression['font'];
        $fallback = $theme['fonts'][$expression['fallbackRole'] ?? $role];
        $candidate = $theme['brandFonts'][$role === 'display' ? 0 : 1] ?? $theme['brandFonts'][0] ?? null;
        if (! StudioDocument::validFont($candidate) || str_contains($candidate, ',')) {
            return $fallback;
        }
        $bundled = StudioFontLibrary::find($candidate);
        $category = $bundled['category'] ?? null;
        if (($expression['requireDisplay'] ?? false) && $bundled !== null && ! in_array($category, ['display', 'condensada'], true)) {
            return $fallback;
        }
        $profile = match (true) {
            ($bundled['family'] ?? null) === 'Unbounded' => 'wide',
            $category === 'condensada' => 'condensed',
            $category === 'mono' => 'mono',
            default => 'regular',
        };

        if (isset($bundled['files'][$expression['style']]) && $expression['room'][$profile]) {
            return $bundled['family'];
        }

        return isset($theme['activeFamilies'][$candidate]) && $expression['room']['private'] ? $candidate : $fallback;
    }

    private function readableInk(string $surface, string $preferred): string
    {
        $background = StudioTemplatePalette::luminance($surface) + 0.05;
        $ink = StudioTemplatePalette::luminance($preferred) + 0.05;
        if (max($background, $ink) / min($background, $ink) >= 4.5) {
            return $preferred;
        }

        return $background / 0.05 >= 1.05 / $background ? '#000000' : '#ffffff';
    }
}
