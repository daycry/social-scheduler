<?php

namespace App\Services\Studio;

use Illuminate\Support\Facades\File;

/** Evaluates only the bindings emitted with the Studio catalog. */
final class StudioTemplateTheme
{
    public function apply(array $document, array $reference, array $kit): array
    {
        $fonts = array_column(
            File::json(resource_path('js/Studio/font-library.json'), flags: JSON_THROW_ON_ERROR),
            null,
            'family',
        );
        $theme = [
            'palette' => StudioTemplatePalette::resolve($reference['palette'], $kit['palette'] ?? [], $reference['darkPaper'] ?? null),
            'fonts' => $reference['fonts'],
            'brandFonts' => $kit['fonts'] ?? [],
            'library' => $fonts,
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
        $candidate = $theme['brandFonts'][$role === 'display' ? 0 : 1] ?? $theme['brandFonts'][0] ?? null;
        if (! StudioDocument::validFont($candidate) || str_contains($candidate, ',')) {
            return $theme['fonts'][$role];
        }
        $bundled = $theme['library'][$candidate] ?? null;
        $profile = match (true) {
            $candidate === 'Unbounded' => 'wide',
            $bundled === null => 'private',
            $bundled['category'] === 'mono' => 'mono',
            default => 'regular',
        };

        return $expression['room'][$profile] && ($bundled === null || isset($bundled['files'][$expression['style']]))
            ? $candidate : $theme['fonts'][$role];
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
