<?php

namespace App\Services;

use App\Exceptions\StorageQuotaExceeded;
use App\Jobs\ImportRemoteMedia;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\DesignExport;
use App\Models\Studio\StudioAsset;
use App\Models\Studio\StudioFont;
use App\Models\User;
use App\Services\Media\DesignResourceIndex;
use App\Services\Media\DriveFileSource;
use App\Services\Media\GiphySource;
use App\Services\Media\UnsafeUrlException;
use App\Services\Media\UrlSource;
use App\Services\Studio\StudioAudioFiles;
use App\Services\Studio\StudioAudioProbe;
use App\Services\Studio\StudioAudioProbeUnavailable;
use Aws\Exception\AwsException;
use Carbon\CarbonInterface;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Stream;
use GuzzleHttp\Psr7\StreamWrapper;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Subida de media. En produccion (R2/S3) el navegador sube directamente con URLs prefirmadas (un PUT
 * o multipart para videos grandes): el binario nunca pasa por PHP-FPM. En dev/test (disco local) la
 * subida se hace contra una ruta de la app (`mode: local`).
 */
class MediaUploadService
{
    public function __construct(
        private readonly MediaStorage $storage,
        private readonly MediaProbe $probe,
        private readonly SafeRemoteFetcher $fetcher,
        private readonly StudioAudioFiles $audioFiles,
    ) {}

    /**
     * Registra el asset y devuelve como subirlo.
     *
     * @return array{asset: MediaAsset, upload: array<string, mixed>, expires_at: CarbonInterface}
     */
    public function initiate(User $user, string $name, string $mime, int $size, bool $allowAudio = false, bool $resource = false): array
    {
        $asset = $this->prepareUpload($user, $name, $mime, $size, $allowAudio || $resource, $resource);
        if ($resource) {
            $asset->import_state = ['resource_upload' => true];
        }
        $this->saveReserved($user, $asset);

        try {
            return $this->ticket($asset, $size, $mime);
        } catch (\Throwable $error) {
            $this->delete($asset);
            throw $error;
        }
    }

    /** Guarda el registro con su reserva en la misma transacción. */
    public function saveReserved(User $user, MediaAsset $asset): void
    {
        DB::transaction(function () use ($user, $asset) {
            $this->reserve($user, $asset->declared_size);
            $asset->save();
        }, attempts: 5);
    }

    /** El llamante persiste los bytes reservados antes de confirmar su transacción. */
    public function reserve(User $user, int $bytes): void
    {
        DB::table('users')->where('id', $user->id)->update(['id' => DB::raw('id')]);
        $this->assertQuotaAvailable($user, $bytes, lock: true);
    }

    /** Si se desconoce el tamaño de salida, exige al menos un byte libre. */
    public function assertQuotaAvailable(User $user, int $bytes = 0, bool $lock = false): void
    {
        $quota = $this->quota($user, $lock);
        if ($quota['used'] >= $quota['limit'] || $bytes > $quota['limit'] - $quota['used']) {
            throw new StorageQuotaExceeded($quota['limit']);
        }
    }

    /** Espacio ocupado: los archivos de Recursos (con las subidas en curso) y las tipografías propias. */
    public function quota(User $user, bool $lock = false): array
    {
        $media = MediaAsset::ownedBy($user)->whereIn('status', [MediaAsset::STATUS_READY, MediaAsset::STATUS_PENDING])
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->sum(DB::raw("CASE WHEN status = 'pendiente' THEN declared_size ELSE COALESCE(size, declared_size) END"));

        $fonts = StudioFont::ownedBy($user->id)->sum('size');

        return ['used' => (int) $media + (int) $fonts, 'limit' => (int) config('media.quota_bytes')];
    }

    private function ticket(MediaAsset $asset, int $size, string $mime): array
    {
        $expires = now()->addMinutes(max(1, (int) config('media.upload_url_ttl')));

        if (! $this->storage->isS3()) {
            return ['asset' => $asset, 'upload' => ['mode' => 'local'], 'expires_at' => $expires];
        }

        $client = $this->storage->client();
        $bucket = $this->storage->bucket();

        if ($size >= (int) config('media.multipart_threshold')) {
            $partSize = max(5 * 1024 * 1024, (int) config('media.part_size'));
            $count = (int) ceil($size / $partSize);

            if ($count > 10000) {
                throw new InvalidArgumentException('El fichero es demasiado grande para subirlo.');
            }

            $created = $client->createMultipartUpload(['Bucket' => $bucket, 'Key' => $asset->path, 'ContentType' => $mime]);
            $asset->upload_id = (string) $created['UploadId'];
            $asset->save();

            $parts = [];
            for ($n = 1; $n <= $count; $n++) {
                $cmd = $client->getCommand('UploadPart', ['Bucket' => $bucket, 'Key' => $asset->path, 'UploadId' => $asset->upload_id, 'PartNumber' => $n]);
                $parts[] = ['number' => $n, 'url' => (string) $client->createPresignedRequest($cmd, $expires)->getUri()];
            }

            return ['asset' => $asset, 'upload' => ['mode' => 'multipart', 'part_size' => $partSize, 'parts' => $parts], 'expires_at' => $expires];
        }

        $cmd = $client->getCommand('PutObject', ['Bucket' => $bucket, 'Key' => $asset->path, 'ContentType' => $mime]);

        return ['asset' => $asset, 'upload' => [
            'mode' => 'single',
            'url' => (string) $client->createPresignedRequest($cmd, $expires)->getUri(),
            'headers' => ['Content-Type' => $mime],
        ], 'expires_at' => $expires];
    }

    /** Prepara el mismo registro pendiente para subidas de cliente y transferencias desde el servidor. */
    public function prepareUpload(User $user, string $name, string $mime, int $size, bool $allowAudio = false, bool $allowDocument = false): MediaAsset
    {
        $kind = $this->kindFor($mime, $allowAudio, $allowDocument);

        if ($size < 1 || $size > (int) config("media.max_bytes.$kind")) {
            throw new InvalidArgumentException($this->tooLarge($kind));
        }

        $asset = new MediaAsset([
            'disk' => $this->storage->diskName(),
            'path' => sprintf('media/%d/%s.%s', $user->id, Str::lower((string) Str::ulid()), $this->extensionFor($mime)),
            'original_name' => Str::limit(basename($name), 200, ''),
            'mime' => $mime,
            'kind' => $kind,
            'declared_size' => $size,
            'status' => MediaAsset::STATUS_PENDING,
        ]);
        $asset->user_id = $user->id;

        return $asset;
    }

    /** Reglas del cuerpo de `complete` (partes de un multipart), compartidas por la web y la API v1. */
    public const COMPLETE_RULES = [
        'parts' => ['sometimes', 'array', 'max:10000'],
        'parts.*.number' => ['required_with:parts', 'integer', 'min:1', 'max:10000'],
        'parts.*.etag' => ['required_with:parts', 'string', 'max:200'],
    ];

    /** Importaciones remotas vivas (pendientes y recientes) que un usuario puede tener a la vez. */
    public const MAX_LIVE_IMPORTS = 3;

    /**
     * Importa media desde una URL publica: valida la URL con `UrlGuard` (sin ninguna peticion a destinos internos), aplica el
     * limite de importaciones vivas por usuario, registra el asset `pendiente` y encola la descarga en la cola `media`.
     * Lo comparten el endpoint web y la herramienta MCP. `$resource` es el destino de `ResourceLibrary::importDestination()`.
     *
     * @throws UnsafeUrlException si la URL no es segura.
     * @throws InvalidArgumentException si hay demasiadas importaciones en curso o el almacenamiento no es local.
     */
    public function importFromUrl(User $user, string $url, ?array $resource = null): MediaAsset
    {
        $this->fetcher->validate($url);

        $source = new UrlSource($this->fetcher, $url);

        $asset = $this->beginLimited($user, MediaAsset::SOURCE_URL, $source->reference(), $source->name(), $resource);

        ImportRemoteMedia::dispatch($asset->id, $url);

        return $asset;
    }

    /**
     * Importa el MP4 de un GIF de Giphy (C-04b, D4): solo hosts de Giphy (lista cerrada, antes de cualquier peticion), `UrlGuard` en cada salto
     * y el mismo limite de importaciones vivas que la URL. `source = giphy`.
     *
     * @throws InvalidArgumentException si la URL no es de Giphy o hay demasiadas importaciones en curso.
     * @throws UnsafeUrlException si la URL no es segura.
     */
    public function importFromGiphy(User $user, string $url, ?array $resource = null): MediaAsset
    {
        $source = new GiphySource($this->fetcher, $url); // lanza InvalidArgumentException fuera de la lista
        $this->fetcher->validate($url);

        $asset = $this->beginLimited($user, MediaAsset::SOURCE_GIPHY, $source->reference(), $source->name(), $resource);

        ImportRemoteMedia::dispatch($asset->id, $url);

        return $asset;
    }

    /**
     * Importa un fichero de Google Drive (C-04b). El token se verifica (`tokeninfo`: `aud` y `drive.file`), se piden los metadatos y
     * se validan tipo y tamano ANTES de crear el asset. El token solo viaja cifrado en el job: no se guarda ni se registra.
     *
     * @throws InvalidArgumentException si el fileId, el token, el tipo, el tamano o el limite de importaciones no valen.
     */
    public function importFromDrive(User $user, string $fileId, #[\SensitiveParameter] string $token, ?array $resource = null): MediaAsset
    {
        $source = new DriveFileSource($this->fetcher, $fileId, $token);
        $meta = $source->inspect();

        $kind = $this->kindFor($meta['mime']);

        if ($meta['size'] !== null && $meta['size'] > (int) config("media.max_bytes.$kind")) {
            throw new InvalidArgumentException($this->tooLarge($kind));
        }

        $asset = $this->beginLimited($user, MediaAsset::SOURCE_DRIVE, $source->reference(), $meta['name'], $resource);

        // `dispatch(new ...)` y no `::dispatch($id, $ref, $token)`: los argumentos variadicos de `dispatch` irian en claro en la traza de una excepcion (CWE-532).
        dispatch(new ImportRemoteMedia($asset->id, $fileId, $token));

        return $asset;
    }

    /**
     * El recuento y el alta van en UNA transaccion con la fila del usuario bloqueada: dos peticiones simultaneas se serializan
     * en vez de pasar las dos el limite (comprobar y crear por separado dejaba una carrera).
     */
    private function beginLimited(User $user, string $source, string $reference, string $name, ?array $resource): MediaAsset
    {
        return DB::transaction(function () use ($user, $source, $reference, $name, $resource) {
            User::query()->whereKey($user->id)->lockForUpdate()->value('id');

            $live = MediaAsset::ownedBy($user->id)
                ->where('status', MediaAsset::STATUS_PENDING)->whereIn('source', [MediaAsset::SOURCE_URL, MediaAsset::SOURCE_DRIVE, MediaAsset::SOURCE_GIPHY])
                ->where('created_at', '>', now()->subHours(6))->count();

            if ($live >= self::MAX_LIVE_IMPORTS) {
                throw new InvalidArgumentException('Ya tienes '.self::MAX_LIVE_IMPORTS.' importaciones en curso; espera a que terminen.');
            }

            return $this->beginImport($user, $source, $reference, $name, $resource);
        });
    }

    /**
     * Registra un asset `pendiente` que `ImportRemoteMedia` rellenara descargando de una URL o de Drive. El parcial vive en
     * `media/{user}/{ulid}.part` (el tipo real aun no se conoce) y el importador lo renombra al terminar. Necesita disco local.
     *
     * @param  'url'|'drive'|'giphy'  $source
     */
    public function beginImport(User $user, string $source, string $reference, string $name, ?array $resource = null): MediaAsset
    {
        if ($this->storage->isS3()) {
            throw new InvalidArgumentException('La importacion remota necesita el almacenamiento local (MEDIA_DISK=local).');
        }

        $asset = new MediaAsset([
            'disk' => $this->storage->diskName(),
            'path' => sprintf('media/%d/%s.part', $user->id, Str::lower((string) Str::ulid())),
            'original_name' => Str::limit(basename($name) ?: 'importado', 200, ''),
            'mime' => 'application/octet-stream',
            'kind' => MediaAsset::KIND_IMAGE,
            'declared_size' => 0,
            'status' => MediaAsset::STATUS_PENDING,
            'source' => $source,
            'source_ref' => Str::limit($reference, 500, ''),
            'import_state' => ['bytes' => 0, 'total' => null, 'passes' => 0] + ($resource === null ? [] : ['resource' => $resource]),
        ]);
        $asset->user_id = $user->id;
        $this->saveReserved($user, $asset);

        return $asset;
    }

    /**
     * Recibe el binario de una subida local (disco local, solo mientras el asset esta pendiente) y lo finaliza. Lo comparten la web y la API v1.
     *
     * @param  resource  $stream
     */
    public function receiveLocal(MediaAsset $asset, $stream): MediaAsset
    {
        $this->assertGenericUpload($asset);
        abort_if($this->storage->isS3() || $this->storage->diskName() !== $asset->disk || $asset->status !== MediaAsset::STATUS_PENDING, 409, 'La subida local no está disponible.');

        $asset = DB::transaction(function () use ($asset) {
            $pending = MediaAsset::ownedBy($asset->user_id)->lockForUpdate()->findOrFail($asset->id);
            abort_unless($pending->status === MediaAsset::STATUS_PENDING, 409, 'La subida local ya ha terminado.');
            $pending->touch();

            return $pending;
        }, attempts: 5);
        if ($asset->kind === MediaAsset::KIND_AUDIO) {
            return $this->audioFiles->locked($asset, fn () => $this->audioFiles->receiveLocal($asset->refresh(), $stream));
        }
        $disk = $this->storage->disk();
        $staged = clone $asset;
        $staged->path = $asset->path.'.upload-'.Str::uuid().'.part';

        try {
            // El byte adicional permite detectar el exceso sin copiar todo el cuerpo de la petición.
            $body = StreamWrapper::getResource(new LimitStream(new Stream($stream), $asset->declared_size + 1));
            abort_unless($disk->writeStream($staged->path, $body), 503, 'No se pudo guardar la subida.');
            abort_if((int) $disk->size($staged->path) < $asset->declared_size, 422, 'La subida está incompleta. Vuelve a enviar el archivo completo.');
            $attributes = $this->inspectUploadedObject($staged);

            return DB::transaction(function () use ($asset, $staged, $disk, $attributes) {
                $pending = $this->lockUpload($asset);
                abort_unless($pending->status === MediaAsset::STATUS_PENDING, 409, 'La subida local ya ha terminado.');

                // El guardado puede reintentarse porque todavía no se ha movido el temporal.
                $pending->forceFill($attributes)->save();
                if ($pending->isReady()) {
                    abort_unless($disk->move($staged->path, $pending->path), 503, 'No se pudo confirmar la subida.');
                } else {
                    $disk->delete($pending->path);
                }

                return $pending;
            }, attempts: 5)->refresh();
        } finally {
            $disk->delete($staged->path);
        }
    }

    /**
     * Cierra una subida desde un cliente (multipart o ya completa) comprobando que es media generica y no un audio o un render del Estudio.
     *
     * @param  list<array{number: int, etag: string}>  $parts
     */
    public function completeClientUpload(MediaAsset $asset, array $parts = []): MediaAsset
    {
        $this->assertGenericUpload($asset);
        $audio = $asset->kind === MediaAsset::KIND_AUDIO;
        $complete = function () use ($asset, $parts, $audio): MediaAsset {
            $asset->refresh();
            if ($asset->status === MediaAsset::STATUS_PENDING && ! $this->storage->for($asset->disk)->isS3()) {
                // Si falla el analizador, la web puede retomar un audio que ya recibió todos los bytes.
                abort_unless($audio && $this->audioFiles->hasCompleteObject($asset), 409, 'El archivo está pendiente. Envía primero el archivo completo.');
            }

            return $this->complete($asset, $parts, timeout: $audio ? 20 : null);
        };

        return $audio ? $this->audioFiles->locked($asset, $complete) : $complete();
    }

    private function assertGenericUpload(MediaAsset $asset): void
    {
        abort_if($asset->kind === MediaAsset::KIND_AUDIO && empty($asset->import_state['resource_upload']), 404);
        abort_if(isset($asset->import_state['studio_av']), 409, 'Este archivo pertenece a una exportación de Studio.');
    }

    /**
     * Finaliza la subida (cierra el multipart si lo hay), comprueba el objeto y extrae los metadatos.
     *
     * @param  list<array{number: int, etag: string}>  $parts
     */
    public function complete(MediaAsset $asset, array $parts = [], ?float $timeout = null): MediaAsset
    {
        $this->guardStudioRender($asset);
        if ($asset->status !== MediaAsset::STATUS_PENDING) {
            return $asset;
        }

        if ($asset->upload_id) {
            if ($parts === []) {
                if ($asset->kind === MediaAsset::KIND_AUDIO && $this->audioFiles->hasCompleteObject($asset)) {
                    $asset->forceFill(['upload_id' => null])->save();

                    return $this->finalize($asset, clientUpload: true);
                }
                throw new InvalidArgumentException('Faltan las partes subidas del multipart.');
            }

            usort($parts, fn ($a, $b) => $a['number'] <=> $b['number']);
            try {
                $this->storage->client()->completeMultipartUpload([
                    'Bucket' => $this->storage->bucket(), 'Key' => $asset->path, 'UploadId' => $asset->upload_id,
                    'MultipartUpload' => ['Parts' => array_map(fn ($p) => ['PartNumber' => $p['number'], 'ETag' => $p['etag']], $parts)],
                ] + ($timeout === null ? [] : ['@retries' => 0, '@http' => ['timeout' => $timeout, 'connect_timeout' => min(5, $timeout)]]));
            } catch (AwsException $e) {
                if ($asset->kind !== MediaAsset::KIND_AUDIO || $e->getAwsErrorCode() !== 'NoSuchUpload'
                    || ! $this->audioFiles->hasCompleteObject($asset)) {
                    throw $e;
                }
            }
            if ($asset->kind === MediaAsset::KIND_AUDIO) {
                // Storage completion and native validation are separate recoverable checkpoints.
                $asset->forceFill(['upload_id' => null])->save();
            }
        }

        return $this->finalize($asset, clientUpload: true);
    }

    /** Valida el objeto y publica el resultado solo mientras la fila siga pendiente. */
    public function finalize(MediaAsset $asset, bool $clientUpload = false): MediaAsset
    {
        $asset->refresh();
        if ($asset->status !== MediaAsset::STATUS_PENDING) {
            return $asset;
        }
        if ($asset->kind === MediaAsset::KIND_AUDIO) {
            $this->guardStudioRender($asset);

            return $this->audioFiles->finalize($asset, waitForObject: $clientUpload && $this->storage->for($asset->disk)->isS3());
        }

        $attributes = $this->inspectUploadedObject($asset, exactSize: $clientUpload);
        $discard = DB::transaction(function () use ($asset, $attributes): bool {
            $pending = $this->lockUpload($asset);
            if ($pending->status !== MediaAsset::STATUS_PENDING) {
                return false;
            }
            abort_unless($pending->path === $asset->path, 409, 'La subida cambió durante su validación.');
            $pending->forceFill($attributes)->save();

            return ! $pending->isReady();
        }, attempts: 5);

        if ($discard) {
            $this->storage->disk()->delete($asset->path);
        }

        return $asset->refresh();
    }

    private function lockUpload(MediaAsset $asset): MediaAsset
    {
        // SQLite omite FOR UPDATE. Toma el bloqueo de escritura antes de leer el estado.
        if (DB::getDriverName() === 'sqlite') {
            DB::table('media_assets')->where('id', $asset->id)->update(['id' => DB::raw('id')]);
        }

        return MediaAsset::ownedBy($asset->user_id)->lockForUpdate()->findOrFail($asset->id);
    }

    /** Inspecciona imágenes, vídeos o PDF. El llamante confirma el resultado y retira los objetos rechazados. */
    public function inspectUploadedObject(MediaAsset $asset, bool $exactSize = false): array
    {
        if ($asset->kind === MediaAsset::KIND_AUDIO) {
            throw new InvalidArgumentException('El audio se finaliza con su servicio específico.');
        }
        if ($asset->getKey() !== null) {
            $this->guardStudioRender($asset);
        }
        $disk = $this->storage->disk();

        if (! $disk->exists($asset->path)) {
            abort_if($exactSize && $asset->upload_id === null, 409, 'El archivo aún no está en el almacenamiento. Termina la subida y vuelve a completar.');

            return $this->invalidUploadAttributes('El fichero no llegó al almacenamiento.');
        }

        $size = (int) $disk->size($asset->path);

        if ($size > (int) config("media.max_bytes.{$asset->kind}")) {
            return $this->invalidUploadAttributes('El fichero supera el tamaño máximo permitido.');
        }

        // Una reserva de cliente declara el tamaño exacto. Los flujos internos pueden usar un tope o desconocer el tamaño.
        if ($size > $asset->declared_size && ($exactSize || $asset->declared_size > 0)) {
            return $this->invalidUploadAttributes('El fichero pesa más de lo declarado al iniciar la subida.');
        }
        if ($exactSize && $size < $asset->declared_size) {
            return $this->invalidUploadAttributes('El fichero pesa menos de lo declarado al iniciar la subida.');
        }

        try {
            $meta = $this->probe->inspect($asset);
        } catch (StudioAudioProbeUnavailable $e) {
            throw $e;
        } catch (RuntimeException $e) {
            return $this->invalidUploadAttributes($e->getMessage());
        }

        $realMime = $meta['mime'];
        unset($meta['mime']);

        if ($realMime !== null && $realMime !== $asset->mime) {
            return $this->invalidUploadAttributes('El contenido no coincide con el tipo de fichero declarado.');
        }

        return $meta + ['size' => $size, 'status' => MediaAsset::STATUS_READY, 'upload_id' => null, 'error' => null];
    }

    public function brandFor(User $user, string $uuid): Brand
    {
        return Brand::ownedBy($user)->where('uuid', $uuid)->firstOrFail();
    }

    /**
     * Borra el registro y despues el fichero (cancela el multipart pendiente si lo hubiera). La comprobacion de
     * «sin publicaciones» y el borrado de la fila van en UNA transaccion con la fila bloqueada: una publicacion que
     * adjunte la media a la vez choca con el lock (y con la FK `restrict`) en vez de quedarse sin fichero. Si la
     * fila no se puede borrar, el fichero queda intacto.
     *
     * @throws \DomainException si la media la usa alguna publicacion.
     */
    public function delete(MediaAsset $asset, ?Brand $fromBrand = null, bool $abandonedOnly = false, ?array $protectedAssets = null): void
    {
        try {
            $this->deleteAsset($asset, $fromBrand, $abandonedOnly, $protectedAssets);
        } catch (QueryException|DeadlockException $error) {
            $cause = $error->getPrevious() ?? $error;
            if ($error instanceof DeadlockException || app(ConcurrencyErrorDetector::class)->causedByConcurrencyError($cause)) {
                Log::warning('media.delete_lock_conflict', ['media_id' => $asset->id, 'owner_id' => $asset->user_id, 'code' => $error->getCode()]);

                throw new \DomainException('Otro proceso está usando el archivo. Vuelve a intentarlo.', previous: $error);
            }
            if (! $abandonedOnly) {
                Log::error('media.delete_query_failed', ['media_id' => $asset->id, 'owner_id' => $asset->user_id, 'code' => $error->getCode()]);
            }
            throw $error;
        }
    }

    private function deleteAsset(MediaAsset $asset, ?Brand $fromBrand, bool $abandonedOnly, ?array $protectedAssets): void
    {
        $this->guardStudioRender($asset, pendingOnly: true);
        if ($fromBrand === null && $asset->kind === MediaAsset::KIND_AUDIO && ! $asset->isReady()) {
            $this->audioFiles->deletePending($asset);

            return;
        }
        $index = app(DesignResourceIndex::class);
        $protectedAssets ??= $asset->isReady() ? $index->protectedAssets($asset->user_id, [$asset->uuid]) : [];
        try {
            DB::transaction(function () use ($asset, $fromBrand, $protectedAssets, $abandonedOnly) {
                if ($fromBrand !== null) {
                    Brand::ownedBy($asset->user_id)->lockForUpdate()->findOrFail($fromBrand->id);
                }
                $locked = MediaAsset::withoutUserScope()->lockForUpdate()->find($asset->id);

                if ($locked === null) {
                    return; // ya borrada por otra peticion
                }

                if ($abandonedOnly && ($locked->isReady() || ! $locked->updated_at->equalTo($asset->updated_at))) {
                    throw new \DomainException('El archivo ya ha terminado de subirse.');
                }
                if ($fromBrand !== null) {
                    // Si cualquier comprobación falla, el rollback también conserva el vínculo.
                    abort_unless($locked->isReady(), 404);
                    StudioAsset::ownedBy($locked->user_id)->where('brand_id', $fromBrand->id)->where('media_asset_id', $locked->id)
                        ->lockForUpdate()->firstOrFail()->delete();
                }
                if (($reason = $locked->usageReason($fromBrand)) !== null) {
                    throw new \DomainException($reason);
                }
                if (isset($protectedAssets[$locked->uuid])) {
                    throw new \DomainException($protectedAssets[$locked->uuid]);
                }
                if ($locked->isReady() && DesignExport::ownedBy($locked->user_id)->whereIn('status', ['pending', 'processing', 'failed'])
                    ->where('options->watermark->logo_id', $locked->uuid)->exists()) {
                    throw new \DomainException('La imagen se usa como marca de agua en una exportación pendiente.');
                }

                $locked->releasePublishedMedia();
                $locked->delete();
            });
        } catch (QueryException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) !== 1451 && ! str_contains($error->getPrevious()->getMessage(), 'FOREIGN KEY constraint failed')) {
                throw $error;
            }
            // Una revisión confirmada después de la consulta del lote conserva el archivo por FK.
            $protected = $index->protectedAssets($asset->user_id, [$asset->uuid]);
            if (isset($protected[$asset->uuid])) {
                throw new \DomainException($protected[$asset->uuid]);
            }
            throw new \DomainException('El archivo se usa en una publicación; quítalo de ella antes de borrarlo.');
        }

        $this->removeObject($asset);
    }

    /**
     * Limpieza de subidas abandonadas: assets `pendiente` (o `invalido`) de mas de `$hours` horas que ninguna
     * publicacion usa. Aborta su multipart abierto (R2 factura las partes huerfanas), borra el objeto y la fila.
     *
     * @return int Registros eliminados.
     */
    public function pruneAbandoned(int $hours): int
    {
        StudioAudioProbe::pruneTemporaries();
        $this->audioFiles->pruneStaging();
        $n = 0;

        MediaAsset::withoutUserScope()
            ->whereIn('status', [MediaAsset::STATUS_PENDING, MediaAsset::STATUS_INVALID])
            ->where(function ($query) use ($hours) {
                $query->where('created_at', '<', now()->subHours($hours))
                    ->orWhere(fn ($q) => $q->where('status', MediaAsset::STATUS_PENDING)
                        ->where('source', MediaAsset::SOURCE_UPLOAD)->whereNull('import_state->studio_av')
                        ->where('updated_at', '<', now()->subHours(max(1, (int) config('media.reservation_ttl_hours')))));
            })
            ->whereDoesntHave('posts')
            ->chunkById(100, function ($assets) use (&$n, $hours) {
                foreach ($assets as $asset) {
                    try {
                        if ($asset->created_at->gte(now()->subHours($hours))) {
                            try {
                                if ($this->hasTransferredBytes($asset)) {
                                    continue;
                                }
                            } catch (\Throwable $error) {
                                Log::warning('media.reservation_probe_failed', ['media_id' => $asset->id, 'disk' => $asset->disk, 'exception' => $error::class]);

                                continue;
                            }
                        }
                        $this->delete($asset, abandonedOnly: true);
                        $n++;
                    } catch (\DomainException) {
                        // se adjunto a una publicacion en el ultimo instante: se conserva
                    } catch (StudioAudioProbeUnavailable) {
                        Log::warning('studio.audio_abandoned_cleanup_deferred', ['media_id' => $asset->id]);
                    } catch (QueryException $error) {
                        Log::warning('media.prune_query_failed', ['media_id' => $asset->id, 'owner_id' => $asset->user_id, 'code' => $error->getCode()]);
                    }
                }
            });

        return $n;
    }

    private function hasTransferredBytes(MediaAsset $asset): bool
    {
        $disk = Storage::disk($asset->disk);
        if ($disk->exists($asset->path) && $disk->size($asset->path) > 0) {
            return true;
        }
        if (! $asset->upload_id) {
            return false;
        }
        try {
            $parts = $this->storage->client()->listParts(['Bucket' => $this->storage->bucket(), 'Key' => $asset->path,
                'UploadId' => $asset->upload_id, 'MaxParts' => 1]);

            return ! empty($parts['Parts']);
        } catch (AwsException $error) {
            if ($error->getAwsErrorCode() !== 'NoSuchUpload') {
                throw $error;
            }

            return $disk->exists($asset->path);
        }
    }

    /** Studio owns its pending allocation through cancellation/retry; only its registrar may publish it. */
    private function guardStudioRender(MediaAsset $asset, bool $pendingOnly = false): void
    {
        $current = MediaAsset::withoutUserScope()->select(['id', 'status', 'import_state'])->find($asset->id);
        if (isset($current?->import_state['studio_av']) && (! $pendingOnly || ! $current->isReady())) {
            throw new \DomainException('Este archivo pertenece a una exportación de Studio; gestiona el trabajo desde su diseño.');
        }
    }

    /**
     * Borra los temporales de subidas locales y las importaciones (`media/{user}/*.part`) de más de `$hours` horas
     * que ningún asset pendiente está usando. Solo disco local.
     *
     * @return int Ficheros eliminados.
     */
    public function pruneOrphanParts(int $hours): int
    {
        if ($this->storage->isS3()) {
            return 0;
        }

        $disk = $this->storage->disk();
        $limit = now()->subHours($hours)->getTimestamp();
        $n = 0;

        foreach ($disk->allFiles('media') as $file) {
            if (! str_ends_with($file, '.part') || $disk->lastModified($file) >= $limit) {
                continue;
            }

            $active = MediaAsset::withoutUserScope()->where('path', $file)->where('status', MediaAsset::STATUS_PENDING)->exists();

            if (! $active) {
                $disk->delete($file);
                $n++;
            }
        }

        return $n;
    }

    /** Aborta el multipart abierto (si lo hay) y borra el objeto; ambos pasos tolerantes a «ya no existe». */
    private function removeObject(MediaAsset $asset): void
    {
        if ($asset->kind === MediaAsset::KIND_AUDIO) {
            $files = $this->audioFiles;
            $files->discardSnapshot($asset);
            $files->deleteStaging($asset);
        }
        $storage = $this->storage->for($asset->disk);
        if ($asset->upload_id && $storage->isS3()) {
            try {
                $storage->client()->abortMultipartUpload(['Bucket' => $storage->bucket(), 'Key' => $asset->path, 'UploadId' => $asset->upload_id]);
            } catch (\Throwable $e) {
                Log::warning('media.multipart_abort_failed', ['media_id' => $asset->id, 'exception' => $e::class]);
            }
        }

        $storage->disk()->delete($asset->path);
        if (in_array($asset->kind, [MediaAsset::KIND_IMAGE, MediaAsset::KIND_VIDEO], true)) {
            $storage->disk()->delete($asset->thumbnailPath());
        }
    }

    public function invalidate(MediaAsset $asset, string $reason): MediaAsset
    {
        $asset->forceFill($this->invalidUploadAttributes($reason))->save();

        return $asset;
    }

    private function invalidUploadAttributes(string $reason): array
    {
        return ['status' => MediaAsset::STATUS_INVALID, 'error' => $reason, 'upload_id' => null];
    }

    /** Motivo de rechazo de un fichero grande, con el máximo de esta instalación. */
    public function tooLarge(string $kind): string
    {
        $noun = match ($kind) {
            MediaAsset::KIND_VIDEO => 'vídeos',
            MediaAsset::KIND_PDF => 'PDF',
            MediaAsset::KIND_AUDIO => 'audio',
            default => 'imágenes',
        };

        return "El fichero supera el tamaño máximo permitido para $noun: ".str_replace('.', ',', Number::fileSize((int) config("media.max_bytes.$kind"), maxPrecision: 1)).'.';
    }

    /**
     * Tipo de media de un MIME. El audio y el PDF solo se admiten por su cauce propio (`$allowAudio` para Studio, `$allowDocument` para el
     * export de Canva): por cualquier otro, un PDF se rechaza explicando que no es media publicable.
     */
    public function kindFor(string $mime, bool $allowAudio = false, bool $allowDocument = false): string
    {
        if ($allowAudio && in_array($mime, (array) config('media.allowed_audio_mimes'), true)) {
            return MediaAsset::KIND_AUDIO;
        }
        if (in_array($mime, (array) config('media.allowed_pdf_mimes'), true)) {
            if ($allowDocument) {
                return MediaAsset::KIND_PDF;
            }

            throw new InvalidArgumentException('Los PDF no se pueden publicar en redes. Los exportados desde Canva se guardan en la página de Canva de la marca, donde puedes verlos y descargarlos.');
        }
        foreach ((array) config('media.allowed_mimes') as $kind => $mimes) {
            if (in_array($mime, $mimes, true)) {
                return $kind;
            }
        }

        throw new InvalidArgumentException('Tipo de archivo no admitido. Usa JPG, PNG, WebP, MP4 o MOV'.($allowAudio ? ', MP3, WAV, M4A, AAC u OGG' : '').($allowDocument ? ', o un PDF' : '').'.');
    }

    public function extensionFor(string $mime): string
    {
        return match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'video/quicktime' => 'mov',
            'audio/mpeg' => 'mp3',
            'audio/wav' => 'wav',
            'audio/mp4' => 'm4a',
            'audio/aac' => 'aac',
            'audio/ogg' => 'ogg',
            'application/pdf' => 'pdf',
            default => 'mp4',
        };
    }
}
