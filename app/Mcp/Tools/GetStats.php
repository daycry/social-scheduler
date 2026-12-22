<?php

namespace App\Mcp\Tools;

use App\Analytics\Period;
use App\Connectors\Network;
use App\Enums\Audience;
use App\Mcp\Abilities;
use App\Models\User;
use App\Services\AggregateAnalytics;
use App\Services\AnalyticsService;
use App\Services\ExternalAccess;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_stats')]
#[Description('Estadísticas de una marca (resumen por red) o de una red concreta en un periodo, con comparación opcional. Sin marca devuelve los totales de TODAS tus marcas (con una fila por marca). null = no disponible (nunca 0).')]
#[IsReadOnly]
class GetStats extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::STATS_READ;
    }

    protected function resource(): ?string
    {
        return 'brand';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->brandSchema($schema, 'Marca (opcional: sin ella, totales de todas las marcas)'),
            'network' => $schema->string()->description(Network::externalListing().'; sin valor = resumen de la marca'),
            'from' => $schema->string()->description('Inicio YYYY-MM-DD (por defecto, 30 días hasta ayer)'),
            'to' => $schema->string()->description('Fin YYYY-MM-DD'),
            'compare' => $schema->string()->enum(Period::COMPARE_MODES)->description('none (por defecto), previous o year'),
            'include_series' => $schema->boolean()->description('Incluir las series diarias (por defecto no)'),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $brand = $this->brandFrom($request, $user, required: false);

        if ($brand === null) {
            return $this->allBrands($request, $user);
        }

        $period = Period::fromInput($request->only(['from', 'to']), $brand->timezone);
        $mode = (string) ($request->get('compare') ?: 'none');

        if (! in_array($mode, Period::COMPARE_MODES, true)) {
            throw new InvalidArgumentException('Modo de comparación no válido.');
        }

        $compare = $period->inputComparison($mode);
        $analytics = app(AnalyticsService::class);
        $withSeries = (bool) $request->get('include_series');

        if ($request->get('network')) {
            $network = Network::tryFrom((string) $request->get('network')) ?? throw new InvalidArgumentException('Red no válida.');
            ExternalAccess::assertNetwork($network);
            $data = $analytics->network($user, $brand, $network, $period, $compare);
            $data['metrics'] = array_map(fn (array $m) => $withSeries ? $m : array_diff_key($m, ['series' => 1]), $data['metrics']);

            return ['brand_id' => $brand->uuid, 'brand_name' => $brand->name] + $data;
        }

        $data = $analytics->summary($user, $brand, $period, $compare, audience: Audience::External);
        $data['cards'] = array_map(fn (array $c) => $withSeries ? $c : array_diff_key($c, ['series' => 1]), $data['cards']);

        return ['brand_id' => $brand->uuid, 'brand_name' => $brand->name] + ExternalAccess::notice($user, $brand) + $data;
    }

    /** Sin marca: los mismos totales que la pagina «Todas las marcas» (dias UTC, sin zona de marca). */
    private function allBrands(Request $request, User $user): array
    {
        if ($request->get('network')) {
            ExternalAccess::assertNetwork((string) $request->get('network'));
            throw new InvalidArgumentException('Para una red concreta indica la marca: brand (su nombre) o brand_id. Sin marca solo hay totales de todas las marcas.');
        }

        $period = Period::fromInput($request->only(['from', 'to']));
        $mode = (string) ($request->get('compare') ?: 'none');

        if (! in_array($mode, Period::COMPARE_MODES, true)) {
            throw new InvalidArgumentException('Modo de comparación no válido.');
        }

        $data = app(AggregateAnalytics::class)->summary($user, $period, $period->inputComparison($mode), Audience::External);
        $withSeries = (bool) $request->get('include_series');
        $data['cards'] = array_map(fn (array $c) => $withSeries ? $c : array_diff_key($c, ['series' => 1]), $data['cards']);

        return ['scope' => 'all_brands'] + ExternalAccess::notice($user) + $data;
    }
}
