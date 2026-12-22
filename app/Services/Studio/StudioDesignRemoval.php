<?php

namespace App\Services\Studio;

use App\Models\Studio\Design;
use App\Models\Studio\DesignExport;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Elimina para siempre un diseño de la papelera. Con su fila caen por clave ajena las revisiones, los accesos, los enlaces, los
 * comentarios y las exportaciones. Los archivos de Recursos y las publicaciones no dependen de él, y un lote trabaja con su propia
 * copia del documento: si estaba exportando este diseño, esa fila falla con su motivo y se puede reintentar.
 */
final class StudioDesignRemoval
{
    public function __construct(private readonly StudioService $studio, private readonly StudioAvLifecycle $av, private readonly StudioAvStorage $workspaces) {}

    public function forever(User $user, Design $design): void
    {
        $this->studio->owned($user, $design, true);

        DB::transaction(function () use ($user, $design): void {
            $current = Design::ownedBy($user->id)->withTrashed()->lockForUpdate()->findOrFail($design->id);
            abort_unless($current->trashed(), 409, 'El diseño no está en la papelera. Muévelo a la papelera antes de eliminarlo para siempre.');
            $exports = DesignExport::ownedBy($user->id)->where('design_id', $current->id)->get(['id', 'user_id', 'format', 'status']);
            [$videos, $images] = $exports->partition(fn (DesignExport $export) => in_array($export->format, ['mp4', 'gif'], true));
            // El proceso nativo de un vídeo solo se detiene con una señal en su espacio de trabajo, que sobrevive a la exportación.
            $cancelled = $videos->whereIn('status', ['pending', 'processing'])->map(fn (DesignExport $export) => $this->av->cancel($user, $export));
            $this->relinkCopies($current);
            $current->forceDelete();
            DB::afterCommit(function () use ($current, $cancelled, $images): void {
                $cancelled->each(fn (DesignExport $export) => rescue(fn () => $this->workspaces->signalCancellation($export)));
                $this->deleteFiles($current, $images->modelKeys());
            });
        }, attempts: 3);
    }

    /** Retirar a un invitado del original alcanza a las copias de sus copias: el eslabón eliminado no corta la cadena. */
    private function relinkCopies(Design $design): void
    {
        if ($design->copied_by_id !== null) {
            Design::withoutUserScope()->withTrashed()->where('copied_from_id', $design->id)->where('copied_by_id', $design->copied_by_id)
                ->toBase()->update(['copied_from_id' => $design->copied_from_id]);
        }
    }

    /**
     * Miniatura y descargas. Lo que el disco no deje borrar, y los espacios de trabajo de vídeo, los retiran las tareas de limpieza.
     *
     * @param  list<int>  $exportIds
     */
    private function deleteFiles(Design $design, array $exportIds): void
    {
        $disk = Storage::disk('local');
        try {
            if ($design->thumbnail_path !== null) {
                $disk->delete($design->thumbnail_path);
            }
            foreach ($exportIds as $id) {
                $disk->deleteDirectory('studio-exports/'.$design->user_id.'/'.$id);
            }
        } catch (Throwable $error) {
            report($error);
        }
    }
}
