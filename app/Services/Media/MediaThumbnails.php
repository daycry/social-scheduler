<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;

class MediaThumbnails
{
    private const SCALE = "scale=w='min(iw,480)':h='min(ih,480)':force_original_aspect_ratio=decrease";

    /** Cuadrícula clara bajo la transparencia: el JPEG no tiene canal alfa y ffmpeg la dejaría en negro. */
    private const BACKDROP = 'if(mod(floor(X/12)+floor(Y/12),2),214,240)*(1-alpha(X,Y)/255)';

    public function response(Request $request, MediaAsset $asset): Response
    {
        abort_unless($asset->isReady() && $asset->thumbnail_etag !== null, 404);
        $response = response('', 200, ['Content-Type' => 'image/jpeg', 'X-Content-Type-Options' => 'nosniff']);
        $response->setPrivate()->setMaxAge(3600)->setEtag($asset->thumbnail_etag);
        if (! $response->isNotModified($request)) {
            $bytes = Storage::disk($asset->disk)->get($asset->thumbnailPath());
            abort_if($bytes === null, 404);
            $response->setContent($bytes);
        }

        return $response;
    }

    public function generate(MediaAsset $asset): void
    {
        $disk = Storage::disk($asset->disk);
        $temporary = null;
        try {
            if ($disk instanceof AwsS3V3Adapter) {
                $temporary = $this->localCopy($disk, $asset->path);
            }
            $input = $temporary ?? $disk->path($asset->path);
            $format = match ($asset->mime) {
                'image/jpeg' => 'jpeg_pipe',
                'image/png' => 'png_pipe',
                'image/webp' => 'webp_pipe',
                'image/gif' => 'gif',
                'video/mp4', 'video/quicktime' => 'mov',
                default => throw new RuntimeException('Formato no admitido.'),
            };
            $process = new Process([
                config('media.ffmpeg'), '-nostdin', '-v', 'error', '-protocol_whitelist', 'file',
                '-f', $format, '-threads', '1', '-i', $input, '-map', '0:v:0', '-frames:v', '1',
                '-vf', $this->filters($asset->mime),
                '-threads', '1', '-c:v', 'mjpeg', '-q:v', '5', '-f', 'image2pipe', 'pipe:1',
            ]);
            $jpeg = $process->setTimeout(config('media.ffmpeg_timeout'))->mustRun()->getOutput();
            if ($jpeg === '') {
                throw new RuntimeException('El archivo no contiene un fotograma.');
            }

            // Publicar el objeto y su ETag bajo el mismo bloqueo que el borrado del recurso.
            DB::transaction(function () use ($asset, $disk, $jpeg) {
                $current = MediaAsset::ownedBy($asset->user_id)->lockForUpdate()->find($asset->id);
                if (! $current?->isReady() || $current->thumbnail_etag !== null) {
                    return;
                }
                if (! $disk->put($current->thumbnailPath(), $jpeg, 'private')) {
                    throw new RuntimeException('No se pudo guardar la miniatura.');
                }
                $current->forceFill(['thumbnail_etag' => hash('sha256', $jpeg), 'thumbnail_failed_at' => null])->save();
            });
        } finally {
            if ($temporary !== null) {
                unlink($temporary);
            }
        }
    }

    private function filters(string $mime): string
    {
        if (! in_array($mime, ['image/png', 'image/webp', 'image/gif'], true)) {
            return self::SCALE;
        }
        $channels = array_map(fn ($c) => "$c='$c(X,Y)*alpha(X,Y)/255+".self::BACKDROP."'", ['r', 'g', 'b']);

        return self::SCALE.',format=gbrap,geq='.implode(':', $channels).":a='255'";
    }

    private function localCopy(FilesystemAdapter $disk, string $path): string
    {
        $input = $disk->readStream($path);
        if (! is_resource($input)) {
            throw new RuntimeException('No se pudo abrir el original.');
        }
        try {
            $file = tempnam(sys_get_temp_dir(), 'mth');
            if ($file === false) {
                throw new RuntimeException('No se pudo crear el temporal.');
            }
            if (file_put_contents($file, $input) === false) {
                unlink($file);
                throw new RuntimeException('No se pudo copiar el original.');
            }

            return $file;
        } finally {
            fclose($input);
        }
    }
}
