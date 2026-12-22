<?php

namespace App\Http\Controllers;

use App\Analytics\Period;
use App\Connectors\Network;
use App\Enums\Audience;
use App\Http\Controllers\Api\ApiController;
use App\Services\AnalyticsService;
use App\Services\ExternalAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Estadísticas de una marca en la API v1 (los mismos servicios que `get_stats` del MCP). */
class AnalyticsApiController extends ApiController
{
    public function __invoke(Request $request, string $brand, AnalyticsService $analytics): JsonResponse
    {
        $brand = $this->ownedBrand($request, $brand);

        return $this->respond($request, 'get_stats', 'brand', $brand->id, function () use ($request, $brand, $analytics) {
            $period = Period::fromInput($request->only(['from', 'to']), $brand->timezone, required: true);
            $data = $request->validate(['network' => ['nullable', Rule::enum(Network::class)], 'compare' => ['nullable', Rule::in(Period::COMPARE_MODES)]]);
            ExternalAccess::assertNetwork($data['network'] ?? null);
            $comparison = $period->inputComparison($data['compare'] ?? 'none');
            $result = isset($data['network']) ? $analytics->network($request->user(), $brand, Network::from($data['network']), $period, $comparison)
                : ExternalAccess::notice($request->user(), $brand) + $analytics->summary($request->user(), $brand, $period, $comparison, audience: Audience::External);

            return ['brand_id' => $brand->uuid, 'brand_name' => $brand->name] + $result;
        });
    }
}
