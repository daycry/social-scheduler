<?php

namespace App\Http\Controllers;

use App\Analytics\Period;
use App\Models\Brand;
use App\Models\Report;
use App\Models\ReportSchedule;
use App\Models\ReportTemplate;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\Reports\ReportBlocks;
use App\Services\Reports\TooManyActiveReports;
use App\Services\ReportService;
use App\Support\CurrentBrand;
use App\Support\CursorPage;
use App\Support\Ownership;
use App\Support\PublicId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Informes (T-40): elegir marca y rango, generar PDF/CSV en la cola `reports`, ver el estado y descargar con enlace
 * firmado y caducable. En la web solo ve y gestiona informes propios (el UserScope hace que uno ajeno responda 404).
 */
class ReportController extends Controller
{
    public function __construct(private readonly ReportService $reports) {}

    public function index(Request $request): Response
    {
        $data = $request->validate(['brand_id' => ['nullable', PublicId::FORMAT]] + CursorPage::RULES);
        $brands = CurrentBrand::brands($request);
        $brand = ! empty($data['brand_id']) ? ($brands->firstWhere('uuid', $data['brand_id']) ?? abort(404)) : CurrentBrand::resolve($request);
        $names = $brands->pluck('name', 'id');
        $brandUuids = $brands->pluck('uuid', 'id');
        $period = Period::make(null, null, $brand?->timezone)->toArray();

        // El historial es de la cuenta. La marca elegida solo configura el formulario de generación.
        $reportQuery = Report::query()->latest('id');
        [$rows, $pagination] = CursorPage::fetch(
            $reportQuery, $data['limit'] ?? null, $data['cursor'] ?? null,
            'reports:u'.$request->user()->id, 20,
        );
        $excluded = $this->reports->excluded($request->user(), $rows);
        // Un pending/processing atascado se muestra como fallido (lo marca de verdad `reports:prune`).
        $items = $rows->map(fn (Report $r) => [
            'id' => $r->uuid, 'brand' => $names[$r->brand_id] ?? '—', 'format' => $r->format,
            'status' => $r->isStuck() ? Report::STATUS_FAILED : $r->status,
            'from' => $r->from->format('Y-m-d'), 'to' => $r->to->format('Y-m-d'), 'compare' => $r->compare,
            'size' => $r->size, 'error' => $r->isStuck() ? ReportService::STUCK_ERROR : $r->error,
            'created_at' => $r->created_at?->toIso8601String(),
            // Enlace estable: al pulsarlo se genera la URL firmada en ese momento (no caduca en pantalla).
            'download_url' => $r->isReady() ? route('reports.link', $r) : null,
            'deletable' => ! $r->isActive(),
        ] + (isset($excluded[$r->id]) ? ['excludes' => $excluded[$r->id]] : []));

        return Inertia::render('Reports/Index', [
            'brands' => $brands->map(fn (Brand $b) => (['id' => $b->uuid] + $b->only(['name', 'timezone'])))->all(),
            'reports' => $items->all(),
            // El sondeo solicita las filas y su paginación juntas. Las recargas que omiten pagination omiten el COUNT.
            'pagination' => fn () => $pagination + array_intersect_key($data, CursorPage::RULES) + [
                'total' => $reportQuery->toBase()->getCountForPagination(),
            ],
            'defaults' => ['brand_id' => $brand?->uuid, 'from' => $period['from'], 'to' => $period['to'], 'compare' => 'none'],
            'templates' => ReportTemplate::query()->orderBy('name')->get()->map(fn (ReportTemplate $t) => [
                'id' => $t->uuid, 'brand_id' => $brandUuids[$t->brand_id] ?? null, 'name' => $t->name, 'blocks' => $t->blocks, 'range_days' => $t->range_days, 'compare' => $t->compare,
            ])->all(),
            'schedules' => ReportSchedule::query()->with('template:id,name')->latest('id')->limit(50)->get()->map(fn (ReportSchedule $x) => [
                'id' => $x->uuid, 'brand_id' => $brandUuids[$x->brand_id] ?? null, 'brand' => $names[$x->brand_id] ?? '—', 'template' => $x->template?->name, 'frequency' => $x->frequency,
                'recipients' => $x->recipients, 'active' => $x->active, 'next_run_at' => $x->next_run_at?->toIso8601String(), 'last_run_at' => $x->last_run_at?->toIso8601String(), 'last_error' => $x->last_error,
            ])->all(),
            'blockTypes' => ReportBlocks::TYPES,
            'limits' => ['blocks' => ReportBlocks::MAX_BLOCKS, 'text' => ReportBlocks::MAX_TEXT, 'title' => ReportBlocks::MAX_TITLE, 'recipients' => (int) config('reports.max_recipients', 5)],
            'polling' => $items->contains(fn ($r) => in_array($r['status'], [Report::STATUS_PENDING, Report::STATUS_PROCESSING], true)),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'brand_id' => ['required', PublicId::FORMAT],
            'compare' => ['nullable', 'in:'.implode(',', Period::COMPARE_MODES)],
            'formats' => ['required', 'array', 'min:1'],
            'formats.*' => ['in:'.implode(',', Report::FORMATS)],
            'blocks' => ['nullable', 'array'],
            'limit' => CursorPage::RULES['limit'],
        ]);

        // El UserScope limita a las marcas del usuario: una ajena no existe para el.
        $brand = Brand::query()->where('uuid', $data['brand_id'])->firstOrFail();
        $compare = $data['compare'] ?? 'none';

        // Rango, comparacion y bloques se validan aqui (error de formulario), no se dejan para que el informe falle en la cola.
        $period = Period::fromInput($request->only(['from', 'to']), required: true);
        $period->inputComparison($compare);

        try {
            $blocks = ($data['blocks'] ?? null) !== null ? ReportBlocks::normalize($data['blocks']) : null;
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['blocks' => $e->getMessage()]);
        }

        try {
            $this->reports->enqueue($request->user(), $brand, $data['formats'], $period, $compare, $blocks);
        } catch (TooManyActiveReports $e) {
            return back()->withErrors(['formats' => $e->getMessage()]);
        }

        return to_route('reports.index', ['brand_id' => $brand->uuid, 'limit' => $data['limit'] ?? null])->with('success', 'Informe en cola. Se generará en unos instantes.');
    }

    /** Vista previa de los bloques con datos reales de la marca y el rango (sin guardar nada ni encolar). */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'brand_id' => ['required', PublicId::FORMAT],
            'compare' => ['nullable', 'in:'.implode(',', Period::COMPARE_MODES)],
            'blocks' => ['required', 'array'],
        ]);
        $brand = Brand::query()->where('uuid', $data['brand_id'])->firstOrFail();
        $period = Period::fromInput($request->only(['from', 'to']), required: true);
        $compare = $period->inputComparison($data['compare'] ?? 'none');

        try {
            $blocks = ReportBlocks::normalize($data['blocks']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['blocks' => [$e->getMessage()]]], 422);
        }

        $dataset = $this->reports->dataset($request->user(), $brand, $period, $compare, $blocks);

        return response()->json(['brand' => $dataset['brand'], 'period' => $dataset['period'], 'comparison' => $dataset['comparison'], 'cards' => $dataset['cards'], 'timeline' => $dataset['timeline'], 'combined' => $dataset['combined'], 'channels' => $dataset['channels'], 'networks' => array_map(fn (array $n) => ['label' => $n['label'], 'notice' => $n['notice'], 'posts' => $n['posts']], $dataset['networks']), 'blocks' => $dataset['blocks']]);
    }

    /** Genera un enlace firmado nuevo (5 min) y redirige a el: el boton Descargar nunca tiene un enlace caducado. */
    public function link(Report $report): RedirectResponse
    {
        Gate::authorize('view', $report);
        abort_unless($report->isReady(), 404);

        return redirect()->to($report->signedDownloadUrl());
    }

    public function destroy(Report $report): RedirectResponse
    {
        Gate::authorize('delete', $report);

        abort_if($report->isActive(), 409, 'El informe aún se está generando.');

        $report->delete(); // el modelo borra tambien el fichero

        return to_route('reports.index')->with('success', 'Informe eliminado.');
    }

    /**
     * Descarga SOLO con firma (sin sesion, para web y agentes MCP). La firma cubre el id y el dueno; aqui se comprueba que el
     * informe es de ese dueno y esta `ready`, y la descarga queda auditada.
     */
    public function download(Request $request, string $report, string $owner, AuditLog $audit): StreamedResponse
    {
        $user = User::query()->where('uuid', $owner)->firstOrFail();
        // Un enlace enviado por email lleva su programacion en la firma: si se pauso o se borro, deja de valer.
        if ($request->query('schedule') !== null) {
            Ownership::ensure(ReportSchedule::ownedBy($user->id)->where('uuid', $request->query('schedule'))->where('active', true)->exists());
        }

        $model = Report::withoutUserScope()->where('uuid', $report)->first();

        abort_unless($user && Ownership::matches($model, $user) && $model->isReady(), 404);

        $disk = Storage::disk(config('filesystems.media'));
        abort_unless($disk->exists($model->path), 404);

        $audit->record($user, 'report_download', AuditLog::OK, 'report', $model->id, $model->format, 'signed-url');

        $brand = Brand::withoutUserScope()->find($model->brand_id);
        $name = $model->downloadName($brand?->name ?? 'marca');
        $mime = $model->format === 'pdf' ? 'application/pdf' : 'text/csv; charset=UTF-8';

        return $disk->download($model->path, $name, ['Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff']);
    }
}
