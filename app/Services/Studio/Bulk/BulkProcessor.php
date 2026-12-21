<?php

namespace App\Services\Studio\Bulk;

use App\Exceptions\OwnershipException;
use App\Exceptions\PostValidationException;
use App\Models\Brand;
use App\Models\MediaAsset;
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

    /** Una exportación que lleva este tiempo sin cambios se ha perdido: ningún render dura tanto. */
    private const STALE_MINUTES = 60;

    /** Calidad de la segunda exportación de una imagen que pesa más de lo que admite su red. */
    private const LIGHT_QUALITY = 0.7;

    private const FAILURE = 'No se pudo crear esta fila por un error inesperado. Vuelve a intentarlo.';

    public function __construct(
        private readonly BulkRuns $runs,
        private readonly StudioService $studio,
        private readonly StudioAutomation $automation,
        private readonly StudioRenderer $renderer,
        private readonly StudioExports $exports,
        private readonly BulkTargets $targets,
    ) {}

    /** @return bool si queda trabajo */
    public function advance(int $runId): bool
    {
        // Condicionado al estado: una cancelación simultánea no se pisa.
        StudioBulkRun::withoutUserScope()->whereKey($runId)->whereIn('status', StudioBulkRun::ACTIVE)->update(['status' => 'processing']);
        $run = StudioBulkRun::withoutUserScope()->find($runId);
        if ($run === null || ! $run->isActive()) {
            return false;
        }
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
        $item = $this->lock($user, $run, $stale, 'pending');
        if ($item === null) {
            return true;
        }
        $design = $item->design_id === null ? null : Design::ownedBy($user->id)->find($item->design_id);
        $export = $item->export_id === null ? null : DesignExport::ownedBy($user->id)->find($item->export_id);
        $reusable = $design !== null && $export !== null && $this->usable($user, $export, $design);
        if ($run->export !== null && ! $reusable && ! $this->hasRoom($user)) {
            return false;
        }

        $row = $plan->row($item->position, $item->values, $item->scheduled_at);
        // La fecha se comprobó al crear el lote. Que pase mientras espera en la cola no invalida un borrador.
        $problems = array_filter($row->problems, fn (array $problem) => $problem['code'] !== 'date_past');
        if ($problems !== []) {
            throw ValidationException::withMessages(['row' => array_column($problems, 'message')]);
        }
        $design ??= $this->studio->create($user, $brand, ['name' => $row->name, 'document' => $this->automation->independent($plan->document($row)), 'folder_id' => $run->folder_id], $run->kit_reference ?? []);
        $item->design_id = $design->id;
        if ($run->export !== null && ! $reusable) {
            $item->export_id = $this->export($user, $design, $run->export)->id;
        }
        $item->fill(['status' => $run->export === null ? 'ready' : 'exporting', 'error' => null])->save();

        return true;
    }

    /** @param  Collection<int, StudioBulkItem>  $open */
    private function reconcile(User $user, StudioBulkRun $run, BulkPlan $plan, Collection $open): void
    {
        $exporting = $run->items()->whereKey($open->modelKeys())->where('status', 'exporting')->with('export:id,status,error,updated_at')->get();
        foreach ($exporting as $item) {
            if ($item->export === null || in_array($item->export->status, ['failed', 'cancelled'], true)) {
                $this->fail($item, $item->export->error ?? 'La exportación de esta fila se canceló o se borró. Vuelve a intentarlo.');
            } elseif ($item->export->status === 'ready') {
                $this->attempt($item, fn () => $this->finish($user, $run, $plan, $item));
            } elseif ($item->export->updated_at->lt(now()->subMinutes(self::STALE_MINUTES))) {
                $this->abandon($user, $item);
            }
        }
    }

    private function abandon(User $user, StudioBulkItem $item): void
    {
        $cancelled = DesignExport::ownedBy($user->id)->whereKey($item->export_id)->whereIn('status', ['pending', 'processing'])->where('updated_at', '<', now()->subMinutes(self::STALE_MINUTES))->update(['status' => 'cancelled']);
        if ($cancelled === 1) {
            $this->fail($item, 'La exportación de esta fila lleva más de una hora sin avanzar. Vuelve a intentarlo.');
        }
    }

    /**
     * La imagen ya está lista: deja el borrador con su texto y su fecha propuesta, sin programarlo. Si dejó de servir, la fila vuelve a
     * exportarse; si pesa demasiado para su red, se exporta una sola vez más con menos calidad.
     */
    private function finish(User $user, StudioBulkRun $run, BulkPlan $plan, StudioBulkItem $stale): bool
    {
        $item = $this->lock($user, $run, $stale, 'exporting');
        if ($item === null) {
            return true;
        }
        $export = DesignExport::ownedBy($user->id)->findOrFail($item->export_id);
        $design = Design::ownedBy($user->id)->find($item->design_id);
        if (! $this->usable($user, $export, $design)) {
            $item->fill(['status' => 'pending'])->save();

            return true;
        }
        if ($run->publication !== null) {
            if ($design !== null && $this->canBeLighter($user, $export, $plan)) {
                if ($this->hasRoom($user)) {
                    $item->fill(['export_id' => $this->export($user, $design, ['format' => 'jpeg', 'quality' => self::LIGHT_QUALITY] + $run->export)->id])->save();
                }

                return true;
            }
            $item->post_id = $this->exports->createPost($user, $export, [
                'text' => $plan->text($item->values), 'scheduled_at' => $item->scheduled_at,
                'targets' => array_map(fn (array $target) => ['account_id' => $target['account']->id, 'content_type' => $target['type']->value, 'options' => $target['options']], $plan->targets),
            ])->id;
        }
        $item->fill(['status' => 'ready', 'error' => null])->save();

        return true;
    }

    /** Es de la revisión actual del diseño y conserva sus imágenes. Sin diseño (borrado a medias) vale la imagen que dejó. */
    private function usable(User $user, DesignExport $export, ?Design $design): bool
    {
        if ($design !== null && $export->revision !== $design->revision) {
            return false;
        }

        return $export->status === 'ready'
            ? MediaAsset::ownedBy($user->id)->whereIn('uuid', $export->media_ids)->where('status', MediaAsset::STATUS_READY)->count() === count($export->media_ids)
            : in_array($export->status, ['pending', 'processing'], true);
    }

    private function canBeLighter(User $user, DesignExport $export, BulkPlan $plan): bool
    {
        $limit = $this->targets->maxBytes($plan->targets);

        return $limit !== null && ($export->format !== 'jpeg' || $export->options['quality'] > self::LIGHT_QUALITY)
            && MediaAsset::ownedBy($user->id)->whereIn('uuid', $export->media_ids)->where('size', '>', $limit)->exists();
    }

    private function hasRoom(User $user): bool
    {
        return DesignExport::ownedBy($user->id)->whereIn('status', ['pending', 'processing'])->count() < (int) config('studio.batch.max_active', 24);
    }

    /** @param  array{format: string, quality: ?float, watermark: bool}  $options */
    private function export(User $user, Design $design, array $options): DesignExport
    {
        return $this->renderer->export($user, $design, ['revision' => $design->revision, 'pages' => array_column($design->document['pages'], 'id')] + array_filter($options, fn (mixed $value) => $value !== null));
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

    /** La fila con el lote bloqueado, o null si otra pasada o una cancelación ya la movió. Mismo orden que reintentar: usuario, lote y fila. */
    private function lock(User $user, StudioBulkRun $run, StudioBulkItem $item, string $status): ?StudioBulkItem
    {
        User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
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
