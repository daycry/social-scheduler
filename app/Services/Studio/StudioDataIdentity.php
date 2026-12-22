<?php

namespace App\Services\Studio;

/**
 * Identidad de marca de tablas y gráficos. Un color que nadie ha elegido (el del editor o el que puso el kit anterior) se asigna por función;
 * uno elegido a mano solo cambia si era un color del kit anterior. Si un color a mano deja de leerse sobre su relleno nuevo, se conservan los dos.
 */
final class StudioDataIdentity
{
    private const SERIES_MINIMUM = 1.3;

    /** Por debajo de este contraste, una serie elegida a mano se confunde con el fondo. */
    private const SERIES_LEGIBLE = 2.0;

    private const MAX_SERIES = 12;

    /** Colores con los que el editor crea una tabla. */
    public const TABLE = ['textColor' => '#111827', 'headerFill' => '#7c3aed', 'headerColor' => '#ffffff', 'cellFill' => '#ffffff', 'borderColor' => '#cbd5e1'];

    /** Texto => relleno sobre el que se lee. */
    private const TABLE_TEXTS = ['textColor' => 'cellFill', 'headerColor' => 'headerFill'];

    /** Colores con los que el editor crea un gráfico. */
    public const CHART = ['text_color' => '#111827', 'axis_color' => '#64748b', 'grid_color' => '#e2e8f0', 'background' => '#ffffff'];

    private const CHART_TEXTS = ['text_color' => 'background', 'axis_color' => 'background'];

    /**
     * @param  array<string, string>  $colors  color del kit anterior en su forma `StudioTemplatePalette::key` => color del kit nuevo
     * @param  array{ink: string, accent: string, paper: string, pop: string, card: string, block: string}  $palette
     * @param  list<string>  $brand  colores del kit nuevo
     * @param  self|null  $previous  identidad del kit anterior, para reconocer los colores que puso
     * @param  bool  $reapplied  el diseño ya tiene este kit: solo lo reciben las tablas y los gráficos que se acaban de añadir
     */
    public function __construct(private readonly array $colors, private readonly array $palette, private readonly array $brand, private readonly ?self $previous = null, private readonly bool $reapplied = false) {}

    public function table(array $table): array
    {
        $colors = array_replace(self::TABLE, array_intersect_key($table, self::TABLE));
        if ($this->reapplied && ! self::untouched($colors, self::TABLE)) {
            return $table;
        }

        return array_replace($table, $this->recolor($colors, self::TABLE, self::TABLE_TEXTS, fn (self $identity, array $style): array => $identity->tableColors($style)));
    }

    public function chart(array $chart): array
    {
        $current = $chart['style'] ?? [];
        $colors = array_replace(self::CHART, array_intersect_key($current, self::CHART));
        $series = $chart['options']['palette'] ?? [];
        $initial = $series === [] || self::same($series, StudioChartSpec::PALETTE);
        if ($this->reapplied && ! ($initial && self::untouched($colors, self::CHART))) {
            return $chart;
        }
        $assigned = $initial || ($this->previous !== null && self::same($series, $this->previous->series($colors['background'])));
        $assign = fn (self $identity, array $style): array => $identity->chartColors($style);
        $style = $this->recolor($colors, self::CHART, self::CHART_TEXTS, $assign);
        $mapped = array_map($this->mapped(...), $series);
        if (! $assigned && self::fades($series, $mapped, $colors['background'], $style['background'], self::SERIES_LEGIBLE)) {
            $mapped = $series;
            $style = $this->recolor($colors, self::CHART, self::CHART_TEXTS, $assign, ['background']);
        }
        $chart['style'] = array_replace($current, $style);
        $chart['options'] = array_replace(['kind' => 'column'], $chart['options'] ?? [], ['palette' => $assigned ? $this->series($style['background']) : $mapped]);

        return $chart;
    }

    /**
     * Primero los rellenos y después los textos, que deben leerse sobre ellos.
     *
     * @param  array<string, string>  $style
     * @param  array<string, string>  $defaults
     * @param  array<string, string>  $texts  texto => su relleno
     * @param  callable(self, array<string, string>): array<string, string>  $assign  color de cada propiedad por su función, con los rellenos dados
     * @param  list<string>  $kept  rellenos que no cambian, ni tampoco los textos a mano que llevan encima
     */
    private function recolor(array $style, array $defaults, array $texts, callable $assign, array $kept = []): array
    {
        $chosen = $this->chosen($style, $defaults, $this->previous === null ? $defaults : $assign($this->previous, $style));
        $next = array_map($this->mapped(...), $chosen);
        $surfaces = $next + $assign($this, $style);
        foreach (array_intersect_key($texts, $chosen) as $text => $fill) {
            if (self::fades([$style[$text]], [$next[$text]], $style[$fill], $surfaces[$fill], StudioTemplatePalette::TEXT_LEGIBLE)) {
                $kept[] = $fill;
            }
        }
        $next = array_intersect_key($style, array_flip($kept)) + array_intersect_key($chosen, array_intersect($texts, $kept)) + $next;

        return array_replace($style, $next + $assign($this, $next + $surfaces));
    }

    /**
     * Colores que eligió la persona. Si el kit anterior ya pintó este elemento, volver a un color inicial del editor también es elegirlo.
     *
     * @param  array<string, string>  $previous  colores que asignó el kit anterior
     * @return array<string, string>
     */
    private function chosen(array $style, array $defaults, array $previous): array
    {
        $assigned = array_filter($style, fn (string $color, string $property): bool => self::same([$color], [$previous[$property]]), ARRAY_FILTER_USE_BOTH);
        $initial = array_filter($style, fn (string $color, string $property): bool => self::same([$color], [$defaults[$property]]), ARRAY_FILTER_USE_BOTH);

        // Un solo color puede coincidir por casualidad con el que habría puesto el kit; dos ya no.
        return array_diff_key($style, $assigned, count(array_diff_key($assigned, $initial)) < 2 ? $initial : []);
    }

    /** Una tabla o un gráfico recién añadidos llevan los colores del editor, quizá sin relleno. */
    private static function untouched(array $style, array $defaults): bool
    {
        return array_all($style, fn (string $color, string $property): bool => StudioTemplatePalette::isTransparent($color) || self::same([$color], [$defaults[$property]]));
    }

    /**
     * Indica si algún color que se distinguía de su relleno deja de hacerlo con los nuevos, o si uno que ya se veía mal empeora.
     *
     * @param  list<string>  $before
     * @param  list<string>  $after
     */
    private static function fades(array $before, array $after, string $oldFill, string $newFill, float $minimum): bool
    {
        return ! StudioTemplatePalette::isTransparent($oldFill) && ! StudioTemplatePalette::isTransparent($newFill)
            && array_any($before, fn (string $color, int $index): bool => StudioTemplatePalette::contrast($after[$index], $newFill) < min($minimum, StudioTemplatePalette::contrast($color, $oldFill)));
    }

    /** @param array<string, string> $style */
    private function tableColors(array $style): array
    {
        ['ink' => $ink, 'accent' => $accent, 'paper' => $paper] = $this->palette;
        $cells = $this->solid($style['cellFill']);
        $text = self::legible($ink, $cells);

        return [
            'textColor' => $text,
            'headerFill' => $accent,
            'headerColor' => StudioTemplatePalette::isTransparent($style['headerFill']) ? $ink : self::legible($paper, $style['headerFill']),
            'cellFill' => $paper,
            'borderColor' => StudioTemplatePalette::mix($cells, $text, 0.2),
        ];
    }

    /** @param array<string, string> $style */
    private function chartColors(array $style): array
    {
        $background = $this->solid($style['background']);
        $text = self::legible($this->palette['ink'], $background);
        $axis = StudioTemplatePalette::mix($text, $background, 0.35);

        return [
            'text_color' => $text,
            'axis_color' => StudioTemplatePalette::contrast($axis, $background) >= StudioTemplatePalette::TEXT_LEGIBLE ? $axis : $text,
            'grid_color' => StudioTemplatePalette::mix($background, $text, 0.12),
            'background' => $this->palette['paper'],
        ];
    }

    /** Colores de serie distinguibles: los vivos de la marca y después sus versiones aclaradas u oscurecidas hacia el fondo. */
    private function series(string $background): array
    {
        $background = $this->solid($background);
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

    /** Lo que no tiene relleno se ve sobre el papel. */
    private function solid(string $fill): string
    {
        return StudioTemplatePalette::isTransparent($fill) ? $this->palette['paper'] : $fill;
    }

    private static function legible(string $text, string $surface): string
    {
        return StudioTemplatePalette::contrast($text, $surface) >= StudioTemplatePalette::TEXT_MINIMUM ? $text : StudioTemplatePalette::extreme($surface);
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
