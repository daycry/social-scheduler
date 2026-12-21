<?php

namespace App\Services\Studio;

/**
 * Identidad de marca de tablas y gráficos. Un color que nadie ha elegido (el del editor o el que puso el kit anterior) se asigna por función;
 * uno elegido a mano solo cambia si era un color del kit anterior.
 */
final class StudioDataIdentity
{
    private const TEXT_MINIMUM = 4.5;

    private const SERIES_MINIMUM = 1.3;

    private const MAX_SERIES = 12;

    /** Colores con los que el editor crea una tabla. */
    private const TABLE = ['textColor' => '#111827', 'headerFill' => '#7c3aed', 'headerColor' => '#ffffff', 'cellFill' => '#ffffff', 'borderColor' => '#cbd5e1'];

    /** Colores con los que el editor crea un gráfico. */
    private const CHART = ['text_color' => '#111827', 'axis_color' => '#64748b', 'grid_color' => '#e2e8f0', 'background' => '#ffffff'];

    /**
     * @param  array<string, string>  $colors  color del kit anterior en su forma `StudioTemplatePalette::key` => color del kit nuevo
     * @param  array{ink: string, accent: string, paper: string, pop: string, card: string, block: string}  $palette
     * @param  list<string>  $brand  colores del kit nuevo
     * @param  self|null  $previous  identidad del kit anterior, para reconocer los colores que puso
     */
    public function __construct(private readonly array $colors, private readonly array $palette, private readonly array $brand, private readonly ?self $previous = null) {}

    public function table(array $table): array
    {
        return array_replace($table, $this->recolor(array_replace(self::TABLE, array_intersect_key($table, self::TABLE)), self::TABLE, fn (self $identity, array $style): array => $identity->tableColors($style)));
    }

    public function chart(array $chart): array
    {
        $current = $chart['style'] ?? [];
        $colors = array_replace(self::CHART, array_intersect_key($current, self::CHART));
        $style = $this->recolor($colors, self::CHART, fn (self $identity, array $style): array => $identity->chartColors($style));
        $series = $chart['options']['palette'] ?? [];
        $chart['style'] = array_replace($current, $style);
        $chart['options'] = array_replace(['kind' => 'column'], $chart['options'] ?? [], ['palette' => match (true) {
            $series === [], self::same($series, StudioChartSpec::PALETTE),
            $this->previous !== null && self::same($series, $this->previous->series($colors['background'])) => $this->series($style['background']),
            default => array_map($this->mapped(...), $series),
        }]);

        return $chart;
    }

    /**
     * Primero los rellenos y después los textos, que deben leerse sobre ellos.
     *
     * @param  array<string, string>  $style
     * @param  array<string, string>  $defaults
     * @param  callable(self, array<string, string>): array<string, string>  $assign  color de cada propiedad por su función, con los rellenos dados
     */
    private function recolor(array $style, array $defaults, callable $assign): array
    {
        $previous = $this->previous === null ? $defaults : $assign($this->previous, $style);
        $untouched = array_filter($style, fn (string $color, string $property): bool => self::same([$color], [$defaults[$property]]) || self::same([$color], [$previous[$property]]), ARRAY_FILTER_USE_BOTH);
        $next = array_map($this->mapped(...), array_diff_key($style, $untouched));
        $surfaces = $next + $assign($this, $style);

        return array_replace($style, $next + $assign($this, $surfaces));
    }

    /** @param array<string, string> $style */
    private function tableColors(array $style): array
    {
        ['ink' => $ink, 'accent' => $accent, 'paper' => $paper] = $this->palette;

        return [
            'textColor' => self::legible($ink, $style['cellFill']),
            'headerFill' => $accent,
            'headerColor' => StudioTemplatePalette::isTransparent($style['headerFill']) ? $ink : self::legible($paper, $style['headerFill']),
            'cellFill' => $paper,
            'borderColor' => StudioTemplatePalette::mix($paper, $ink, 0.2),
        ];
    }

    /** @param array<string, string> $style */
    private function chartColors(array $style): array
    {
        ['ink' => $ink, 'paper' => $paper] = $this->palette;

        return [
            'text_color' => self::legible($ink, $style['background']),
            'axis_color' => StudioTemplatePalette::mix($ink, $paper, 0.35),
            'grid_color' => StudioTemplatePalette::mix($paper, $ink, 0.12),
            'background' => $paper,
        ];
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

    private static function legible(string $text, string $surface): string
    {
        return StudioTemplatePalette::isTransparent($surface) || StudioTemplatePalette::contrast($text, $surface) >= self::TEXT_MINIMUM
            ? $text
            : StudioTemplatePalette::extreme($surface);
    }

    /**
     * @param  list<string>  $first
     * @param  list<string>  $second
     */
    private static function same(array $first, array $second): bool
    {
        return array_map(StudioTemplatePalette::key(...), $first) === array_map(StudioTemplatePalette::key(...), $second);
    }

    private function mapped(string $color): string
    {
        return $this->colors[StudioTemplatePalette::key($color)] ?? $color;
    }
}
