<?php

namespace App\Http\Controllers\Api;

use App\Analytics\Period;
use App\Models\Report;
use App\Models\ReportTemplate;
use App\Services\AuditLog;
use App\Services\Reports\ReportBlocks;
use App\Services\ReportService;
use App\Support\PublicId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Informes de la API v1 (los mismos servicios que `generate_report` y `get_report` del MCP): se encolan y se consultan por id. */
class ReportApiController extends ApiController
{
    public function __construct(AuditLog $auditLog, private readonly ReportService $reports)
    {
        parent::__construct($auditLog);
    }

    public function store(Request $request, string $brand): JsonResponse
    {
        $brand = $this->ownedBrand($request, $brand);
        $data = $request->validate([
            'format' => ['required', Rule::in(Report::FORMATS)],
            'compare' => ['nullable', Rule::in(Period::COMPARE_MODES)],
            'template_id' => ['nullable', PublicId::FORMAT],
            'blocks' => ['nullable', 'array', 'max:'.ReportBlocks::MAX_BLOCKS],
        ]);
        $period = Period::fromInput($request->only(['from', 'to']), $brand->timezone);
        $template = isset($data['template_id']) ? (ReportTemplate::ownedBy($request->user()->id)->where('uuid', $data['template_id'])->firstOrFail()) : null;

        return $this->respond($request, 'generate_report', 'report', null, fn () => $this->reports->request($request->user(), $brand, $data, $template, $period), 202);
    }

    public function show(Request $request, string $report): JsonResponse
    {
        $found = Report::ownedBy($request->user()->id)->where('uuid', $report)->firstOrFail();

        return $this->respond($request, 'get_report', 'report', $found->id, fn () => $this->reports->status($found));
    }
}
