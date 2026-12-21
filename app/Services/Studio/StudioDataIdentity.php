<?php

namespace App\Services\Studio;

/** Identidad de marca de tablas y gráficos: conserva la equivalencia de los colores que ya eran de la marca y, si no hay ninguno, los asigna por función. */
final class StudioDataIdentity
{
    private const TEXT_MINIMUM = 4.5;

    private const SERIES_MINIMUM = 1.3;

    private const MAX_SERIES = 12;

    /**
     * @param  array<string, string>  $colors  color del kit anterior en su forma `StudioTemplatePalette::key` => color del kit nuevo
     * @param  array{ink: string, accent: string, paper: string, pop: string, card: string, block: string}  $palette
     * @param  list<string>  $brand  colores del kit nuevo
     */
    public function __construct(private readonly array $colors, private readonly array $palette, private readonly array $brand) {}

    public function table(array $table): array
    {
        ['ink' => $ink, 'accent' => $accent, 'paper' => $paper] = $this->palette;
        $table = $this->recolor($table, [
            'textColor' => $ink, 'headerFill' => $accent, 'headerColor' => $paper, 'cellFill' => $paper, 'borderColor' => StudioTemplatePalette::mix($paper, $ink, 0.2),
        ]);

        return $this->legible($this->legible($table, 'textColor', 'cellFill'), 'headerColor', 'headerFill');
    }

    public function chart(array $chart): array
    {
        ['ink' => $ink, 'paper' => $paper] = $this->palette;
        $chart['style'] = $this->legible($this->recolor($chart['style'] ?? [], [
            'text_color' => $ink, 'axis_color' => StudioTemplatePalette::mix($ink, $paper, 0.35), 'grid_color' => StudioTemplatePalette::mix($paper, $ink, 0.12), 'background' => $paper,
        ]), 'text_color', 'background');
        $series = $chart['options']['palette'] ?? [];
        $chart['options'] = array_replace(['kind' => 'column'], $chart['options'] ?? [], [
            'palette' => $this->knows($series) ? array_map($this->mapped(...), $series) : $this->series($chart['style']['background']),
        ]);

        return $chart;
    }

    /** @param array<string, string> $roles color de cada propiedad según su función */
    private function recolor(array $style, array $roles): array
    {
        $current = array_intersect_key($style, $roles);
        $known = $this->knows($current);
        foreach ($roles as $property => $color) {
            $value = $current[$property] ?? null;
            if ($known && $value !== null) {
                $style[$property] = $this->mapped($value);
            } elseif ($value === null || ! StudioTemplatePalette::isTransparent($value)) {
                $style[$property] = $color;
            }
        }

        return $style;
    }

    /** Colores de serie distinguibles: los vivos de la marca y después sus versiones aclaradas u oscurecidas hacia el fondo. */
    private function series(string $background): array
    {
        $background = StudioTemplatePalette::isTransparent($background) ? $this->palette['paper'] : $background;
        $vivid = array_filter($this->brand, fn (string $color) => ! StudioTemplatePalette::isNeutral($color));
        $series = [];
        foreach ([0, 0.35, 0.6] as $tint) {
            foreach ([$this->palette['accent'], $this->palette['pop'], ...$vivid, $this->palette['block']] as $color) {
                $shade = $tint === 0 ? $color : StudioTemplatePalette::mix($color, $background, $tint);
                if (StudioTemplatePalette::contrast($shade, $background) >= self::SERIES_MINIMUM) {
                    $series[StudioTemplatePalette::key($shade)] ??= $shade;
                }
            }
        }

        return array_slice(array_values($series), 0, self::MAX_SERIES) ?: [$this->palette['ink']];
    }

    private function legible(array $style, string $text, string $surface): array
    {
        if (! StudioTemplatePalette::isTransparent($style[$surface]) && StudioTemplatePalette::contrast($style[$text], $style[$surface]) < self::TEXT_MINIMUM) {
            $style[$text] = StudioTemplatePalette::extreme($style[$surface]);
        }

        return $style;
    }

    /** El blanco y el negro están en casi cualquier diseño: no bastan para saber que la capa seguía el kit. */
    private function knows(array $colors): bool
    {
        return array_any($colors, fn (string $color) => isset($this->colors[$key = StudioTemplatePalette::key($color)]) && ! in_array($key, StudioTemplatePalette::COMMON, true));
    }

    private function mapped(string $color): string
    {
        return $this->colors[StudioTemplatePalette::key($color)] ?? $color;
    }
}
