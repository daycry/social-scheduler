<?php

namespace App\Services\Studio;

use App\Models\Studio\Design;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Archivos temporales de `studio-previews/{usuario}`, en el disco privado: una carpeta por render de vista previa o miniatura, que su trabajo
 * borra al terminar, y las vistas previas ya hechas (`{diseño}-{uuid}`), que se entregan durante diez minutos. La carpeta es la del propietario.
 */
final class StudioPreviewFiles
{
    public const ROOT = 'studio-previews';

    public const TTL_SECONDS = 600;

    /** Margen para que nadie borre una imagen que se está entregando. */
    private const FILE_MAX_AGE = self::TTL_SECONDS + 300;

    /** Muy por encima del tiempo máximo de un render. */
    private const FOLDER_MAX_AGE = 3600;

    public function folder(User $user): string
    {
        return self::ROOT.'/'.$user->id.'/'.Str::uuid();
    }

    /** Conserva la imagen de un render fuera de su carpeta de trabajo. */
    public function keep(int $ownerId, int $designId, string $source): string
    {
        $path = self::ROOT.'/'.$ownerId.'/'.$designId.'-'.Str::uuid().'.'.pathinfo($source, PATHINFO_EXTENSION);
        if (! Storage::disk('local')->move($source, $path)) {
            throw new StudioRenderFailure('No se pudo guardar la vista previa.');
        }
        touch(Storage::disk('local')->path($path));

        return $path;
    }

    /**
     * Vistas previas de un diseño que aún no han caducado.
     *
     * @return list<string>
     */
    public function of(Design $design): array
    {
        return array_values(array_filter(Storage::disk('local')->files(self::ROOT.'/'.$design->user_id), fn (string $file) => str_starts_with(basename($file), $design->id.'-')));
    }

    /** Borra las carpetas que dejó un corte del worker y las imágenes caducadas. */
    public function prune(): int
    {
        $disk = Storage::disk('local');
        $removed = 0;
        foreach ($disk->directories(self::ROOT) as $owner) {
            foreach ($disk->directories($owner) as $folder) {
                $removed += (int) (Str::isUuid(basename($folder)) && $this->olderThan($folder, self::FOLDER_MAX_AGE) && $disk->deleteDirectory($folder));
            }
            foreach ($disk->files($owner) as $file) {
                $removed += (int) (Str::isUuid(Str::after(pathinfo($file, PATHINFO_FILENAME), '-')) && $this->olderThan($file, self::FILE_MAX_AGE) && $disk->delete($file));
            }
        }

        return $removed;
    }

    private function olderThan(string $path, int $seconds): bool
    {
        // Su trabajo puede haberlo borrado mientras se recorre el directorio.
        $modified = @filemtime(Storage::disk('local')->path($path));

        return $modified !== false && $modified < now()->getTimestamp() - $seconds;
    }
}
