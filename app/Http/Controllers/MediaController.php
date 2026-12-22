<?php

namespace App\Http\Controllers;

use App\Http\Requests\CompleteMediaRequest;
use App\Http\Requests\DestroyMediaRequest;
use App\Http\Requests\ImportDriveMediaRequest;
use App\Http\Requests\ImportMediaUrlRequest;
use App\Http\Requests\ListMediaRequest;
use App\Http\Requests\StoreMediaRequest;
use App\Http\Requests\ViewMediaThumbnailRequest;
use App\Models\MediaAsset;
use App\Services\Media\MediaThumbnails;
use App\Services\Media\UnsafeUrlException;
use App\Services\MediaListing;
use App\Services\MediaStorage;
use App\Services\MediaUploadService;
use App\Services\Studio\StudioAudioProbeUnavailable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/** Endpoints JSON de la subida de media (prefirmado, finalizacion, subida local de dev, borrado). */
class MediaController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly MediaUploadService $uploads,
        private readonly MediaStorage $storage,
    ) {}

    /** Media lista del usuario (selector del compositor y biblioteca), con el contrato de cursor comun de la API v1. */
    public function index(ListMediaRequest $request, MediaListing $listing): JsonResponse
    {
        $data = $request->validated();

        return response()->json($listing->page($request->user(), $data['status'] ?? null, $data['limit'] ?? null, $data['cursor'] ?? null, web: true, kind: $data['kind'] ?? null, filters: $data));
    }

    /** Registra el asset y devuelve las URLs prefirmadas (single/multipart) o el modo local. */
    public function store(StoreMediaRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $result = $this->uploads->initiate($request->user(), $data['name'], $data['mime'], (int) $data['size']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $upload = $result['upload'];
        if ($upload['mode'] === 'local') {
            $upload['url'] = route('media.upload', $result['asset'], absolute: false);
        }

        return response()->json(['asset' => $result['asset']->toPublicArray(), 'upload' => $upload], 201);
    }

    /** Importa media desde una URL publica (C-04a): valida con `UrlGuard`, responde 202 con el asset `pendiente` y descarga en la cola `media`. */
    public function importUrl(ImportMediaUrlRequest $request): JsonResponse
    {
        $destination = $request->destination();

        try {
            $asset = $this->uploads->importFromUrl($request->user(), $request->validated('url'), $destination);
        } catch (UnsafeUrlException|InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['asset' => $asset->toPublicArray()], 202);
    }

    /**
     * Importa un fichero de Google Drive (C-04b) con el token del Picker. Solo se acepta si el Picker esta configurado (clave, app id y client id).
     * El token no se guarda: viaja cifrado en el job y caduca en 1 h.
     */
    public function importDrive(ImportDriveMediaRequest $request): JsonResponse
    {
        $data = $request->validated();
        $destination = $request->destination();

        try {
            $asset = $this->uploads->importFromDrive($request->user(), $data['file_id'], $data['access_token'], $destination);
        } catch (UnsafeUrlException|InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['asset' => $asset->toPublicArray()], 202);
    }

    /** Estado de un asset (para sondear el progreso de una importacion). */
    public function show(MediaAsset $asset): JsonResponse
    {
        $this->authorize('view', $asset);

        return response()->json(['asset' => $asset->toPublicArray()]);
    }

    /** Subida directa a la app, solo con el disco local (dev/test). En produccion (R2) no se usa. */
    public function upload(Request $request, MediaAsset $asset): JsonResponse
    {
        $this->authorize('update', $asset);

        $stream = $request->getContent(true);
        try {
            $asset = $this->uploads->receiveLocal($asset, $stream);
        } finally {
            is_resource($stream) && fclose($stream);
        }

        return response()->json(['asset' => $asset->toPublicArray()]);
    }

    /** Cierra la subida (multipart) y extrae los metadatos. */
    public function complete(CompleteMediaRequest $request, MediaAsset $asset): JsonResponse
    {
        $data = $request->validated();

        try {
            $asset = $this->uploads->completeClientUpload($asset, $data['parts'] ?? []);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['asset' => $asset->toPublicArray()], $asset->isReady() ? 200 : 422);
    }

    /**
     * Fichero de la media ya guardada, solo para su dueño (previsualizacion del compositor). En disco local se sirve con
     * soporte de rangos (los videos se pueden adelantar); con R2 redirige a una URL temporal firmada.
     */
    public function file(MediaAsset $asset): BinaryFileResponse|RedirectResponse
    {
        $this->authorize('view', $asset);
        abort_unless($asset->isReady(), 404);

        if ($this->storage->isS3()) {
            return redirect()->away($asset->publicUrl(30));
        }

        $disk = $this->storage->disk();
        abort_unless($disk->exists($asset->path), 404);

        return response()->file($disk->path($asset->path), [
            'Content-Type' => $asset->mime,
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate()->setMaxAge(3600);
    }

    public function thumbnail(ViewMediaThumbnailRequest $request, MediaThumbnails $thumbnails): Response
    {
        return $thumbnails->response($request, $request->media());
    }

    /** Descarga del original como adjunto, solo para su dueño. */
    public function download(MediaAsset $asset): BinaryFileResponse|RedirectResponse
    {
        $this->authorize('view', $asset);
        abort_unless($asset->isReady(), 404);

        if ($this->storage->isS3()) {
            return redirect()->away($asset->downloadUrl(30));
        }

        $disk = $this->storage->disk();
        abort_unless($disk->exists($asset->path), 404);

        return response()->file($disk->path($asset->path), [
            'Content-Type' => $asset->mime,
            'Content-Disposition' => $asset->downloadDisposition(),
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate();
    }

    public function destroy(DestroyMediaRequest $request, MediaAsset $asset): JsonResponse
    {
        $data = $request->validated();
        $brand = isset($data['brand_id']) ? $this->uploads->brandFor($request->user(), $data['brand_id']) : null;
        try {
            $this->uploads->delete($asset, $brand);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (StudioAudioProbeUnavailable $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json(['ok' => true]);
    }
}
