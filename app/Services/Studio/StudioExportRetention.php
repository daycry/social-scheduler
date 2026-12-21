<?php

namespace App\Services\Studio;

use App\Models\Studio\DesignExport;
use App\Models\Studio\StudioAvWorkspace;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/** Caducidad de los ficheros de `studio-exports`. Uno que no se pueda volver a obtener por otra vía no caduca nunca. */
final class StudioExportRetention
{
    /** Margen entre dejar de ofrecer la descarga y borrarla: los enlaces ya firmados (10 min) terminan de funcionar. */
    private const GRACE_MINUTES = 60;

    /** Una carpeta sin dueño más reciente puede ser de un render o una miniatura en curso. */
    private const ORPHAN_HOURS = 24;

    public function __construct(private readonly StudioAvStorage $workspaces) {}

    /** @return array{expired: int, removed: int, deferred: int} */
    public function prune(): array
    {
        return ['expired' => $this->expire()] + $this->sweep();
    }

    private function expire(): int
    {
        $days = DesignExport::downloadDays();
        if ($days === 0) {
            return 0;
        }

        return DesignExport::withoutUserScope()->where('status', 'ready')->whereNotNull('path')->recoverable()
            ->where('ready_at', '<', now()->subDays($days)->subMinutes(self::GRACE_MINUTES))
            ->update(['path' => null, 'disk' => null, 'file_expired_at' => now()]);
    }

    /** @return array{removed: int, deferred: int} */
    private function sweep(): array
    {
        $disk = Storage::disk('local');
        $result = ['removed' => 0, 'deferred' => 0];
        foreach ($disk->directories('studio-exports') as $owner) {
            foreach ($disk->directories($owner) as $parent) {
                foreach ($disk->directories($parent) as $folder) {
                    if (! preg_match('#^studio-exports/\d+/(\d+)/([0-9a-f-]{36})$#D', $folder, $match)) {
                        continue;
                    }
                    try {
                        $removed = $this->remove($folder, (int) $match[1], $match[2]);
                    } catch (StudioAvWorkspaceBusy) {
                        $removed = null;
                    } catch (Throwable $error) {
                        report($error);
                        $removed = null;
                    }
                    $result['removed'] += (int) $removed;
                    $result['deferred'] += (int) ($removed === null);
                }
            }
        }

        return $result;
    }

    /** Si ha borrado la carpeta; null si no ha podido y queda para la próxima pasada. */
    private function remove(string $folder, int $exportId, string $uuid): ?bool
    {
        $workspace = StudioAvWorkspace::withoutUserScope()->where('uuid', $uuid)->first(['id', 'export_id']);
        if ($workspace !== null) {
            // `studio:recover` gestiona los espacios sin terminar; aquí solo se libera el de una descarga caducada.
            if (! DesignExport::withoutUserScope()->whereKey($workspace->export_id)->where('status', 'ready')->whereNotNull('file_expired_at')->exists()) {
                return false;
            }

            return $this->workspaces->locked($workspace->id, function (StudioAvWorkspace $current): bool {
                $this->workspaces->removeWorkspace($current);

                return (bool) $current->delete();
            });
        }
        $path = DesignExport::withoutUserScope()->whereKey($exportId)->value('path');
        if (($path !== null && Str::startsWith($path, $folder.'/')) || $this->touchedAt($folder) > now()->subHours(self::ORPHAN_HOURS)->getTimestamp()) {
            return false;
        }

        if (Storage::disk('local')->deleteDirectory($folder)) {
            return true;
        }
        Log::warning('studio.export_folder_not_deleted', ['folder' => $folder]);

        return null;
    }

    private function touchedAt(string $folder): int
    {
        $disk = Storage::disk('local');

        return max(array_map(fn (string $path) => (int) filemtime($disk->path($path)), [$folder, ...$disk->allFiles($folder)]));
    }
}
