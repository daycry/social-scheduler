<?php

namespace App\Services\Studio;

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use League\Flysystem\UnableToReadFile;
use Throwable;

final class StudioPreviewRenderer
{
    public function __construct(private readonly StudioRenderer $renderer) {}

    /** @return array{path: string, mime: string} */
    public function page(User $owner, Brand $brand, array $document, string $pageId, int $maxSide, string $directory): array
    {
        try {
            $output = $this->renderer->previewPage($owner, $brand, $document, $pageId, $maxSide, $directory);
        } catch (StudioRenderFailure|ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            throw new StudioRenderFailure('No se pudo ejecutar el renderizador de vistas previas dentro de sus límites.', previous: $e);
        }

        $disk = Storage::disk('local');
        [$width, $height] = $this->dimensions($disk->path($output), 'image/jpeg');
        if (max($width, $height) > $maxSide) {
            // El renderizador admite escalas desde 0,1. Aplica también los límites por debajo de ese mínimo.
            $scale = $maxSide / max($width, $height);
            $scaledWidth = max(1, (int) round($width * $scale));
            $scaledHeight = max(1, (int) round($height * $scale));
            $jpeg = @imagecreatefromjpeg($disk->path($output));
            $target = imagecreatetruecolor($scaledWidth, $scaledHeight);
            $output = $directory.'/preview.jpg';
            if ($jpeg === false || ! imagecopyresampled($target, $jpeg, 0, 0, 0, 0, $scaledWidth, $scaledHeight, $width, $height)
                || ! imagejpeg($target, $disk->path($output), 82)) {
                throw new StudioRenderFailure('No se pudo reducir el JPEG de la vista previa.');
            }
        }

        return $this->image($output, 'image/jpeg', $maxSide);
    }

    /** @return array{path: string, mime: string} */
    public function export(MediaAsset $asset, string $format, ?int $atMs, int $maxSide, string $directory): array
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory($directory);
        $source = $this->exportPath($asset, $directory.'/source.'.$format);
        $ratio = "min(1,$maxSide/max(iw,ih))";
        $scale = "scale=w='max(1,floor(iw*$ratio+0.5))':h='max(1,floor(ih*$ratio+0.5))'";
        if ($atMs !== null) {
            $output = $directory.'/preview.jpg';
            $seconds = sprintf('%d.%03d', intdiv($atMs, 1000), $atMs % 1000);
            $demuxer = $format === 'mp4' ? 'mov' : 'gif';
            // La búsqueda conserva las muestras anteriores necesarias para ver el fotograma activo en t=0 tras el desplazamiento.
            $this->ffmpeg([
                '-f', $demuxer, '-ss', $seconds, '-noaccurate_seek', '-threads', '1', '-i', $source, '-map', '0:v:0',
                '-vf', "fps=fps=1000:start_time=0:round=up,$scale:out_range=full,format=yuvj444p",
                '-frames:v', '1', '-threads', '1', '-q:v', '3', '-update', '1', $disk->path($output),
            ], 'extraer el fotograma');
            if (! $disk->exists($output)) {
                throw ValidationException::withMessages(['at_ms' => ['No hay un fotograma en el instante indicado.']]);
            }

            return $this->image($output, 'image/jpeg', $maxSide);
        }

        $output = $directory.'/preview.webp';
        $this->dimensions($source, $asset->mime);
        $this->ffmpeg([
            '-f', $format.'_pipe', '-threads', '1', '-i', $source, '-map', '0:v:0', '-vf', $scale,
            '-frames:v', '1', '-threads', '1', '-c:v', 'libwebp', '-quality', '82', '-f', 'webp', $disk->path($output),
        ], 'reducir la imagen');

        return $this->image($output, 'image/webp', $maxSide);
    }

    private function exportPath(MediaAsset $asset, string $temporary): string
    {
        $source = Storage::disk($asset->disk);
        if (config('filesystems.disks.'.$asset->disk.'.driver') === 'local') {
            $path = $source->path($asset->path);
            if (! is_file($path) || ! is_readable($path) || filesize($path) < 1) {
                throw new StudioRenderFailure('El archivo de la exportación ya no está disponible.');
            }

            return $path;
        }

        try {
            $stream = $source->readStream($asset->path);
        } catch (UnableToReadFile $e) {
            throw new StudioRenderFailure('El archivo de la exportación ya no está disponible.', previous: $e);
        }
        if (! is_resource($stream)) {
            throw new StudioRenderFailure('El archivo de la exportación ya no está disponible.');
        }

        $disk = Storage::disk('local');
        try {
            if (! $disk->put($temporary, $stream) || $disk->size($temporary) < 1) {
                throw new StudioRenderFailure('No se pudo copiar el archivo de la exportación para previsualizarlo.');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $disk->path($temporary);
    }

    private function ffmpeg(array $arguments, string $operation): void
    {
        $binary = config('media.ffmpeg');
        if (blank($binary)) {
            throw new StudioRenderFailure('Configura FFmpeg en el servidor para generar la vista previa de la exportación.');
        }
        try {
            $result = Process::timeout(30)->quietly()->run([
                $binary, '-hide_banner', '-loglevel', 'error', '-nostdin', '-protocol_whitelist', 'file', '-filter_threads', '1', ...$arguments,
            ]);
        } catch (ProcessTimedOutException $e) {
            throw new StudioRenderFailure("FFmpeg superó el tiempo permitido para $operation.", previous: $e);
        } catch (Throwable $e) {
            throw new StudioRenderFailure('No se pudo iniciar FFmpeg. Comprueba el entorno audiovisual del servidor.', previous: $e);
        }
        if (! $result->successful()) {
            throw new StudioRenderFailure("FFmpeg no pudo $operation. Comprueba el entorno audiovisual y el archivo de la exportación.");
        }
    }

    /** @return array{int, int} */
    private function dimensions(string $path, string $mime): array
    {
        $info = @getimagesize($path);
        if ($info === false || $info['mime'] !== $mime || min($info[0], $info[1]) < 1) {
            throw new StudioRenderFailure('No se obtuvo una imagen válida para la vista previa.');
        }

        return [$info[0], $info[1]];
    }

    /** @return array{path: string, mime: string} */
    private function image(string $output, string $mime, int $maxSide): array
    {
        $path = Storage::disk('local')->path($output);
        $size = @filesize($path);
        if ($size === false || $size < 1 || $size > max(2_000_000, $maxSide * $maxSide)
            || max($this->dimensions($path, $mime)) > $maxSide) {
            throw new StudioRenderFailure('No se pudo obtener una imagen que cumpla el límite de la vista previa.');
        }

        return ['path' => $output, 'mime' => $mime];
    }
}
