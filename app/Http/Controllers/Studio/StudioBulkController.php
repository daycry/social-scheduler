<?php

namespace App\Http\Controllers\Studio;

use App\Enums\Audience;
use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\BulkCreateRequest;
use App\Http\Requests\Studio\BulkPreviewRequest;
use App\Http\Requests\Studio\BulkRetryRequest;
use App\Http\Requests\Studio\ListBulkRunsRequest;
use App\Models\Brand;
use App\Models\Studio\Design;
use App\Models\Studio\StudioBulkRun;
use App\Services\AuditLog;
use App\Services\Studio\Bulk\BulkRuns;
use App\Services\Studio\StudioEditor;
use App\Support\CurrentBrand;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Creación en lote: las páginas de la web y las operaciones, iguales en la web y en la API v1. */
class StudioBulkController extends Controller
{
    public function __construct(private readonly BulkRuns $runs, private readonly AuditLog $audit) {}

    public function index(ListBulkRunsRequest $request, Brand $brand): Response|JsonResponse
    {
        $filters = $request->validated();
        $list = $this->runs->list($request->user(), $brand, $filters);
        if ($request->expectsJson() || $request->routeIs('api.*')) {
            return response()->json($list);
        }

        return Inertia::render('Studio/Bulk/Index', ['brand' => ['id' => $brand->uuid] + $brand->only(['name', 'timezone']), 'runs' => $list['runs'],
            'pagination' => Arr::except($list, 'runs') + ['cursor' => $filters['cursor'] ?? null, 'limit' => $filters['limit'] ?? null]]);
    }

    public function create(Request $request, Design $design, StudioEditor $editor): Response|RedirectResponse
    {
        try {
            $props = $this->runs->start($request->user(), $design, $editor);
        } catch (ValidationException $e) {
            return redirect()->route('studio.designs.edit', $design)->with('error', $e->getMessage());
        }
        CurrentBrand::align(request(), (int) $design->brand_id);

        return Inertia::render('Studio/Bulk/Create', $props);
    }

    public function preview(BulkPreviewRequest $request, Design $design): JsonResponse
    {
        return response()->json($this->audit->rejections($request->user(), 'preview_bulk', 'design', $design->id, $design->brand_id,
            fn () => $this->runs->preview($request->user(), $design, $request->validated(), Audience::of($request), $request->canSeeAccounts())));
    }

    public function store(BulkCreateRequest $request, Design $design): JsonResponse
    {
        $result = $this->audit->rejections($request->user(), 'create_bulk', 'design', $design->id, $design->brand_id,
            fn () => $this->runs->create($request->user(), $design, $request->validated(), Audience::of($request)));

        return $this->run($request, $result['run'], $result['created'] ? 201 : 200);
    }

    public function show(Request $request, StudioBulkRun $run): Response|JsonResponse
    {
        if ($request->expectsJson() || $request->routeIs('api.*')) {
            return $this->run($request, $run);
        }
        $props = ['run' => $this->runs->present($request->user(), $run)];
        CurrentBrand::align(request(), (int) $run->brand_id);

        return Inertia::render('Studio/Bulk/Show', $props);
    }

    public function cancel(Request $request, StudioBulkRun $run): JsonResponse
    {
        return $this->run($request, $this->runs->cancel($request->user(), $run));
    }

    public function retry(BulkRetryRequest $request, StudioBulkRun $run): JsonResponse
    {
        return $this->run($request, $this->runs->retry($request->user(), $run, $request->validated()));
    }

    private function run(Request $request, StudioBulkRun $run, int $status = 200): JsonResponse
    {
        // La página del lote consulta su propia dirección: sin `no-store`, el botón Atrás podría enseñar este JSON en su lugar.
        return response()->json(['run' => $this->runs->present($request->user(), $run)], $status, ['Cache-Control' => 'private, no-store']);
    }
}
