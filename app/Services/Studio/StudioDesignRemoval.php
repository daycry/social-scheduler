<?php

namespace App\Services\Studio;

use App\Models\Studio\Design;
use App\Models\Studio\DesignExport;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Elimina para siempre un diseño de la papelera. Con su fila caen por clave ajena las revisiones, los accesos, los enlaces, los
 * comentarios y las exportaciones, y sus invitados pierden también las copias que sacaron de él. Los archivos de Recursos y
 * las publicaciones no dependen de él, y un lote trabaja con su propia copia del documento: si estaba exportando este diseño, esa
 * fila falla con su motivo y se puede reintentar.
 */
final class StudioDesignRemoval
{
    public function __construct(
        private readonly StudioService $studio,
        private readonly StudioCollab $collab,
        private readonly StudioAvLifecycle $av,
        private readonly StudioAvStorage $workspaces,
        private readonly StudioPreviewFiles $previews,
    ) {}

    public function forever(User $user, Design $design): void
    {
        $this->studio->owned($user, $design, true);

        DB::transaction(function () use ($user, $design): void {
            // Mismo orden que exportar y que avanzar un lote: usuario, diseño y exportaciones.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $current = Design::ownedBy($user->id)->withTrashed()->lockForUpdate()->findOrFail($design->id);
            abort_unless($current->trashed(), 409, 'El diseño no está en la papelera. Muévelo a la papelera antes de eliminarlo para siempre.');
            $exports = DesignExport::ownedBy($user->id)->where('design_id', $current->id)->lockForUpdate()->get(['id', 'user_id', 'format', 'status']);
            [$videos, $images] = $exports->partition(fn (DesignExport $export) => in_array($export->format, ['mp4', 'gif'], true));
            // El proceso nativo de un vídeo solo se detiene con una señal en su espacio de trabajo, que sobrevive a la exportación.
            $cancelled = $videos->whereIn('status', ['pending', 'processing'])->map(fn (DesignExport $export) => $this->av->cancel($user, $export));
            $this->collab->withdrawAll($current);
            $current->forceDelete();
            DB::afterCommit(function () use ($current, $cancelled, $images): void {
                $cancelled->each(fn (DesignExport $export) => rescue(fn () => $this->workspaces->signalCancellation($export)));
                $this->deleteFiles($current, $images->modelKeys());
            });
        }, attempts: 3);
    }

    /**
     * Miniatura, vistas previas y descargas. Lo que el disco no deje borrar queda en el registro y lo retiran después
     * `studio:prune-previews` y `studio:prune-exports`; los espacios de trabajo de vídeo, `studio:recover`.
     *
     * @param  list<int>  $exportIds
     */
    private function deleteFiles(Design $design, array $exportIds): void
    {
        $disk = Storage::disk('local');
        $left = [];
        try {
            foreach (array_filter([$design->thumbnail_path, ...$this->previews->of($design)]) as $file) {
                $disk->delete($file) || $left[] = $file;
            }
            foreach ($exportIds as $id) {
                $directory = 'studio-exports/'.$design->user_id.'/'.$id;
                $disk->deleteDirectory($directory) || $left[] = $directory;
            }
        } catch (Throwable $error) {
            report($error);
        }
        if ($left !== []) {
            Log::warning('studio.removal_files_left', ['design' => $design->id, 'paths' => $left]);
        }
    }
}
