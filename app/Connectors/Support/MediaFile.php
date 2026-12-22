<?php

namespace App\Connectors\Support;

use App\Connectors\Exceptions\PermanentPublishException;
use App\Connectors\Exceptions\TransientPublishException;
use Aws\Exception\AwsException;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Lectura completa de una imagen del almacenamiento para enviarla a una red. Los videos se leen por trozos (`MediaChunkReader`). */
final class MediaFile
{
    /** `error_code` de un fichero que no esta, esta vacio o no se deja leer. */
    public const UNREADABLE = 'media_ilegible';

    /** @param  string  $message  texto para el usuario si el fichero no se puede leer */
    public static function bytes(?string $disk, ?string $path, string $message): string
    {
        if ($disk === null || $path === null) {
            throw new PermanentPublishException($message, self::UNREADABLE);
        }

        try {
            $bytes = (string) Storage::disk($disk)->get($path);
        } catch (Throwable $e) {
            // El almacenamiento remoto no responde: pasajero. Solo «no existe» (404) es definitivo.
            $cause = $e->getPrevious();
            if ($cause instanceof AwsException && $cause->getStatusCode() !== 404) {
                throw new TransientPublishException('No se pudo consultar el almacenamiento; se reintentará.', 'lectura_media', $e);
            }

            throw new PermanentPublishException($message, self::UNREADABLE, $e);
        }

        if ($bytes === '') {
            throw new PermanentPublishException($message, self::UNREADABLE);
        }

        return $bytes;
    }
}
