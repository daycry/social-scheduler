<?php

namespace App\Services\Studio;

use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Entrega un archivo privado que nunca cambia de contenido. El navegador puede guardarlo, pero pregunta antes de cada uso: el llamante
 * comprueba el permiso en todas las peticiones y, si el archivo es el mismo, la respuesta es un 304 sin abrirlo. Ningún proxy lo guarda.
 */
final class StudioFileResponse
{
    /** @param string $etag identifica el contenido; `$size` es el tamaño registrado, si se conoce. */
    public static function make(Request $request, string $diskName, string $path, string $mime, string $etag, ?int $size = null): StreamedResponse
    {
        $response = new StreamedResponse(null, 200, ['Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff', 'Accept-Ranges' => 'bytes']);
        $response->setPrivate()->setEtag($etag);
        $response->headers->addCacheControlDirective('no-cache');
        if ($response->isNotModified($request)) {
            return $response;
        }

        $disk = Storage::disk($diskName);
        abort_unless($disk->exists($path), 404);
        $stored = (int) $disk->size($path);
        abort_unless($stored > 0 && ($size === null || $stored === $size), 404);
        $range = $request->headers->has('If-Range') && $request->headers->get('If-Range') !== $response->getEtag() ? null : $request->header('Range');
        [$start, $end] = $range === null ? [0, $stored - 1] : (self::range($range, $stored) ?? [null, null]);
        if ($start === null) {
            $response->headers->set('Content-Range', 'bytes */'.$stored);

            return $response->setStatusCode(416)->setCallback(static function (): void {});
        }
        if ($range !== null) {
            $response->setStatusCode(206)->headers->set('Content-Range', "bytes $start-$end/$stored");
        }

        if ($disk instanceof AwsS3V3Adapter && $range !== null) {
            $stream = $disk->getClient()->getObject(['Bucket' => config('filesystems.disks.'.$diskName.'.bucket'), 'Key' => $path, 'Range' => "bytes=$start-$end"])['Body']->detach();
        } else {
            $stream = $disk->readStream($path);
            if (is_resource($stream) && $start > 0 && fseek($stream, $start) !== 0) {
                fclose($stream);
                abort(416, 'El almacenamiento no admite ese rango.');
            }
        }
        abort_unless(is_resource($stream), 404);
        $length = $end - $start + 1;
        $response->headers->set('Content-Length', (string) $length);

        return $response->setCallback(static fn () => self::send($stream, $length));
    }

    /** @return array{int, int}|null nulo si el rango no se puede servir */
    private static function range(string $header, int $size): ?array
    {
        if (preg_match('/^bytes=(\d*)-(\d*)$/D', trim($header), $matches) !== 1 || ($matches[1] === '' && $matches[2] === '')) {
            return null;
        }
        [$start, $end] = $matches[1] === ''
            ? [(int) $matches[2] > 0 ? max(0, $size - (int) $matches[2]) : $size, $size - 1]
            : [(int) $matches[1], $matches[2] === '' ? $size - 1 : min($size - 1, (int) $matches[2])];

        return $start >= $size || $start > $end ? null : [$start, $end];
    }

    /** @param resource $stream */
    private static function send($stream, int $length): void
    {
        try {
            while ($length > 0 && ! feof($stream)) {
                $bytes = fread($stream, min(65536, $length));
                if ($bytes === false || $bytes === '') {
                    break;
                }
                echo $bytes;
                $length -= strlen($bytes);
            }
        } finally {
            fclose($stream);
        }
    }
}
