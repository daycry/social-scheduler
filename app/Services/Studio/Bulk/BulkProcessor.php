<?php

namespace App\Services\Studio\Bulk;

use App\Exceptions\OwnershipException;
use App\Exceptions\PostValidationException;
use App\Models\Brand;
use App\Models\Studio\Design;
use App\Models\Studio\DesignExport;
use App\Models\Studio\StudioBulkItem;
use App\Models\Studio\StudioBulkRun;
use App\Models\User;
use App\Services\Studio\StudioAutomation;
use App\Services\Studio\StudioExports;
use App\Services\Studio\StudioRenderer;
use App\Services\Studio\StudioService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Avanza un lote: crea los diseños pendientes mientras haya sitio para exportar y convierte en borrador los ya exportados.
 *
 * Cada fila va en su propia transacción con el lote bloqueado, así que una fila que falla no afecta a las demás y repetir una pasada,
 * cancelar a la vez o perder el worker a medias nunca crea dos veces lo mismo.
 */
final class BulkProcessor
{
    /** Segundos por pasada; lo que quede sigue en la siguiente, muy por debajo del límite del job. */
    private const BUDGET = 40;

    private const FAILURE = 'No se pudo crear esta fila por un error inesperado. Vuelve a intentarlo.';

    public function __construct(
        private readonly BulkRuns $runs,
        private readonly StudioService $studio,
        private readonly StudioAutomation $automation,
        private readonly StudioRenderer $renderer,
        private readonly StudioExports $exports,
    ) {}

    /** @return bool si queda trabajo */
    public function advance(int $runId): bool
    {
        $run = StudioBulkRun::withoutUserScope()->find($runId);
        if ($run === null || ! $run->isActive()) {
            return false;
        }
        $run->forceFill(['status' => 'processing'])->touch();
        $user = User::query()->findOrFail($run->user_id);
        $brand = Brand::ownedBy($user->id)->findOrFail($run->brand_id);
        $open = $run->items()->whereIn('status', ['pending', 'exporting'])->get();
        $deadline = now()->addSeconds(self::BUDGET);
        try {
            $plan = $this->runs->planFor($user, $brand, $run, $open->pluck('values')->all());
            $blocked = implode(' ', array_column($plan->issues, 'message'));
        } catch (ValidationException|OwnershipException $e) {
            $blocked = $e->getMessage();
        }
        if ($blocked !== '') {
            $open->each(fn (StudioBulkItem $item) => $this->fail($item, $blocked));

            return $this->close($run);
        }

        foreach ($open->where('status', 'pending') as $item) {
            if (now()->gte($deadline) || ! $this->attempt($item, fn () => $this->start($user, $brand, $run, $plan, $item))) {
                break;
            }
        }
        $this->reconcile($user, $run, $plan, $open);

        return $this->close($run);
    }

    /** Crea (o reutiliza) el diseño de la fila y encola su exportación. Devuelve false si no hay sitio para otra exportación. */
    private function start(User $user, Brand $brand, StudioBulkRun $run, BulkPlan $plan, StudioBulkItem $stale): bool
    {
        // Mismo orden de bloqueo que cancelar y reintentar: usuario, lote y fila.
        User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        $item = $this->lock($run, $stale, 'pending');
        if ($item === null) {
            return true;
        }
        $export = $run->export === null || $item->export_id === null ? null : DesignExport::ownedBy($user->id)->find($item->export_id);
        $reusable = $export !== null && in_array($export->status, ['pending', 'processing', 'ready'], true);
        if ($run->export !== null && ! $reusable && DesignExport::ownedBy($user->id)->whereIn('status', ['pending', 'processing'])->count() >= (int) config('studio.batch.max_active', 24)) {
            return false;
        }

        $row = $plan->row($item->position, $item->values, $item->scheduled_at);
        // La fecha se comprobó al crear el lote. Que pase mientras espera en la cola no invalida un borrador.
        $problems = array_filter($row->problems, fn (array $problem) => $problem['code'] !== 'date_past');
        if ($problems !== []) {
            throw ValidationException::withMessages(['row' => array_column($problems, 'message')]);
        }
        $design = $item->design_id === null ? null : Design::ownedBy($user->id)->find($item->design_id);
        if ($design === null) {
            $design = $this->studio->create($user, $brand, ['name' => $row->name, 'document' => $this->automation->independent($plan->document($row)), 'folder_id' => $run->folder_id], $run->kit_reference ?? []);
            $reusable = false;
        }
        $item->design_id = $design->id;
        if ($run->export !== null && ! $reusable) {
            $item->export_id = $this->renderer->export($user, $design, ['revision' => $design->revision, 'pages' => array_column($design->document['pages'], 'id')] + array_filter($run->export, fn (mixed $value) => $value !== null))->id;
        }
        $item->fill(['status' => $run->export === null ? 'ready' : 'exporting', 'error' => null])->save();

        return true;
    }

    /** @param  Collection<int, StudioBulkItem>  $open */
    private function reconcile(User $user, StudioBulkRun $run, BulkPlan $plan, Collection $open): void
    {
        $exporting = $run->items()->whereKey($open->modelKeys())->where('status', 'exporting')->with('export:id,status,error')->get();
        foreach ($exporting as $item) {
            if ($item->export === null || in_array($item->export->status, ['failed', 'cancelled'], true)) {
                $this->fail($item, $item->export->error ?? 'La exportación de esta fila se canceló o se borró. Vuelve a intentarlo.');
            } elseif ($item->export->status === 'ready') {
                $this->attempt($item, fn () => $this->finish($user, $run, $plan, $item));
            }
        }
    }

    /** La imagen ya está lista: deja el borrador con su texto y su fecha propuesta, sin programarlo. */
    private function finish(User $user, StudioBulkRun $run, BulkPlan $plan, StudioBulkItem $stale): bool
    {
        $item = $this->lock($run, $stale, 'exporting');
        if ($item === null) {
            return true;
        }
        if ($run->publication !== null) {
            $item->post_id = $this->exports->createPost($user, DesignExport::ownedBy($user->id)->findOrFail($item->export_id), [
                'text' => $plan->text($item->values), 'scheduled_at' => $item->scheduled_at,
                'targets' => array_map(fn (array $target) => ['account_id' => $target['account']->id, 'content_type' => $target['type']->value, 'options' => $target['options']], $plan->targets),
            ])->id;
        }
        $item->fill(['status' => 'ready', 'error' => null])->save();

        return true;
    }

    /** Ejecuta un paso de la fila en su transacción; si falla, no deja nada a medias y la fila queda con su motivo. */
    private function attempt(StudioBulkItem $item, callable $step): bool
    {
        try {
            return DB::transaction($step);
        } catch (ValidationException|PostValidationException $e) {
            $this->fail($item, collect($e->errors())->flatten()->unique()->implode(' '));
        } catch (Throwable $e) {
            report($e);
            $this->fail($item, self::FAILURE);
        }

        return true;
    }

    /** La fila con el lote bloqueado, o null si otra pasada o una cancelación ya la movió. */
    private function lock(StudioBulkRun $run, StudioBulkItem $item, string $status): ?StudioBulkItem
    {
        $active = StudioBulkRun::withoutUserScope()->lockForUpdate()->findOrFail($run->id)->isActive();

        return $active ? StudioBulkItem::query()->where('status', $status)->lockForUpdate()->find($item->id) : null;
    }

    private function fail(StudioBulkItem $item, string $reason): void
    {
        StudioBulkItem::query()->whereKey($item->id)->whereIn('status', ['pending', 'exporting'])->update(['status' => 'failed', 'error' => Str::limit($reason, 990)]);
    }

    private function close(StudioBulkRun $run): bool
    {
        return DB::transaction(function () use ($run): bool {
            $current = StudioBulkRun::withoutUserScope()->lockForUpdate()->findOrFail($run->id);
            if (! $current->isActive()) {
                return false;
            }
            if ($current->items()->whereIn('status', ['pending', 'exporting'])->exists()) {
                return true;
            }
            $current->forceFill(['status' => 'completed', 'finished_at' => now()])->save();

            return false;
        });
    }
}
