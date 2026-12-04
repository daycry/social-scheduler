<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\ReportSchedule;
use App\Models\ReportTemplate;
use App\Support\PublicId;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\HtmlString;

/** Informes programados (T-21): PDF semanal o mensual por email. Aislados por usuario; la plantilla debe ser de la misma marca. */
class ReportScheduleController extends Controller
{
    public const MAX_PER_USER = 10;

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'brand_id' => ['required', PublicId::FORMAT],
            'report_template_id' => ['required', PublicId::FORMAT],
            'frequency' => ['required', 'in:'.implode(',', ReportSchedule::FREQUENCIES)],
            'recipients' => ['required', 'array', 'min:1', 'max:'.(int) config('reports.max_recipients', 5)],
            'recipients.*' => ['required', 'string', 'max:190', 'email:rfc,strict'],
        ]);
        $brand = Brand::query()->where('uuid', $data['brand_id'])->firstOrFail();
        $template = ReportTemplate::query()->where('brand_id', $brand->id)->where('uuid', $data['report_template_id'])->firstOrFail(); // plantilla ajena o de otra marca = 404

        if (ReportSchedule::query()->count() >= self::MAX_PER_USER) {
            return back()->withErrors(['recipients' => 'Has llegado al maximo de '.self::MAX_PER_USER.' programaciones.']);
        }

        ReportSchedule::create([
            'user_id' => $request->user()->id, 'brand_id' => $brand->id, 'report_template_id' => $template->id,
            'frequency' => $data['frequency'], 'recipients' => $this->recipients($data['recipients']), 'active' => true,
            'next_run_at' => ReportSchedule::nextRun($data['frequency'], $brand->timezone),
        ]);

        return to_route('reports.index', ['brand_id' => $brand->uuid])->with('success', 'Informe programado.');
    }

    public function update(Request $request, ReportSchedule $schedule): RedirectResponse
    {
        $data = $request->validate([
            'active' => ['sometimes', 'boolean'],
            'frequency' => ['sometimes', 'in:'.implode(',', ReportSchedule::FREQUENCIES)],
            'recipients' => ['sometimes', 'array', 'min:1', 'max:'.(int) config('reports.max_recipients', 5)],
            'recipients.*' => ['required', 'string', 'max:190', 'email:rfc,strict'],
        ]);
        $brand = Brand::query()->find($schedule->brand_id);
        $changes = [];

        if (array_key_exists('recipients', $data)) {
            $changes['recipients'] = $this->recipients($data['recipients']);
        }

        if (array_key_exists('frequency', $data) && $data['frequency'] !== $schedule->frequency) {
            $changes['frequency'] = $data['frequency'];
            $changes['next_run_at'] = ReportSchedule::nextRun($data['frequency'], $brand?->timezone);
        }

        if (array_key_exists('active', $data)) {
            $changes['active'] = (bool) $data['active'];

            if ($changes['active'] && ! $schedule->active) {
                $changes['next_run_at'] = ReportSchedule::nextRun($changes['frequency'] ?? $schedule->frequency, $brand?->timezone); // no envia lo atrasado al reactivar
                $changes['last_error'] = null;
            }
        }

        $schedule->update($changes);

        return to_route('reports.index', ['brand_id' => $brand?->uuid])->with('success', 'Programacion actualizada.');
    }

    public function destroy(ReportSchedule $schedule): RedirectResponse
    {
        $brandId = Brand::query()->whereKey($schedule->brand_id)->value('uuid');
        $schedule->delete();

        return to_route('reports.index', ['brand_id' => $brandId])->with('success', 'Programacion eliminada.');
    }

    /** Pagina de confirmacion de la baja (GET firmado): sin efectos secundarios, para que escaneres y prefetchers de correo no den de baja a nadie. */
    public function confirmUnsubscribe(Request $request, string $schedule): HttpResponse
    {
        $email = mb_strtolower(trim((string) $request->query('email')));

        return response()->view('unsubscribe', self::page(false, $request->fullUrl(), new HtmlString('Se quitará <strong>'.e($email).'</strong> de los destinatarios de este informe programado.')), 200, ['X-Robots-Tag' => 'noindex']);
    }

    /** Baja con enlace firmado (POST, sin sesion ni CSRF: RFC 8058 one-click; la firma protege): quita a ESE destinatario de ESA programacion; si no queda ninguno, la pausa. Idempotente. */
    public function unsubscribe(Request $request, string $schedule): HttpResponse
    {
        $email = mb_strtolower(trim((string) $request->query('email')));
        $model = ReportSchedule::withoutUserScope()->where('uuid', $schedule)->first();

        if ($model) {
            $left = array_values(array_filter((array) $model->recipients, fn ($r) => $r !== $email));
            $model->update($left === [] ? ['recipients' => [], 'active' => false] : ['recipients' => $left]);
        }

        return response()->view('unsubscribe', self::page(true), 200, ['X-Robots-Tag' => 'noindex']);
    }

    /** Textos de la pagina de baja comun (`resources/views/unsubscribe.blade.php`, la misma del resumen semanal). */
    private static function page(bool $done, string $action = '', ?HtmlString $detail = null): array
    {
        return [
            'done' => $done, 'action' => $action, 'detail' => $detail, 'title' => 'Baja del informe programado',
            'question' => '¿Dejar de recibir este informe?', 'doneText' => 'Ya no recibirás este informe programado.',
        ];
    }

    /**
     * @param  list<string>  $emails
     * @return list<string>
     */
    private function recipients(array $emails): array
    {
        return array_values(array_unique(array_map(fn (string $e) => mb_strtolower(trim($e)), $emails)));
    }
}
