<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\CompleteMediaRequest;
use App\Http\Requests\DestroyMediaRequest;
use App\Http\Requests\ImportMediaUrlRequest;
use App\Http\Requests\ListMediaRequest;
use App\Http\Requests\StoreMediaRequest;
use App\Mcp\Abilities;
use App\Models\MediaAsset;
use App\Services\AuditLog;
use App\Services\Media\MediaTransfers;
use App\Services\Media\UnsafeUrlException;
use App\Services\MediaListing;
use App\Services\MediaUploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Media del usuario en la API v1: los mismos servicios que la web y el MCP (`MediaListing`, `MediaUploadService`), con los errores y la
 * auditoria de `ApiController`. No devuelve las URLs de sesion de la web (`preview_url`, `download_url`).
 */
class MediaApiController extends ApiController
{
    public function __construct(AuditLog $auditLog, private readonly MediaUploadService $uploads, private readonly MediaListing $listing)
    {
        parent::__construct($auditLog);
    }

    public function index(ListMediaRequest $request): JsonResponse
    {
        $data = $request->validated();

        return $this->respond($request, 'list_media', 'media', null, fn () => $this->listing->page($request->user(), $data['status'] ?? null, $data['limit'] ?? null, $data['cursor'] ?? null, kind: $data['kind'] ?? null, filters: $data));
    }

    public function show(Request $request, string $asset): JsonResponse
    {
        $asset = $this->listing->owned($request->user(), $asset);

        return $this->respond($request, 'get_media', 'media', $asset->id, fn () => ['asset' => MediaListing::present($asset)]);
    }

    public function downloadLink(Request $request, string $asset, MediaTransfers $transfers): JsonResponse
    {
        return $this->respond($request, 'download_media', 'media', $asset, fn () => $transfers->download($request->user(), $asset))
            ->header('Cache-Control', 'private, no-store');
    }

    /** Registra el fichero y devuelve como subirlo (`upload.mode`: local, single o multipart). */
    public function store(StoreMediaRequest $request): JsonResponse
    {
        $data = $request->validated();

        return $this->respond($request, 'initiate_media_upload', 'media', null, function () use ($request, $data) {
            $result = $this->uploads->initiate($request->user(), $data['name'], $data['mime'], (int) $data['size']);
            $upload = $result['upload'];
            if ($upload['mode'] === 'local') {
                $upload['url'] = route('api.media.upload', $result['asset'], absolute: false);
            }

            return ['id' => $result['asset']->uuid, 'asset' => MediaListing::present($result['asset']), 'upload' => $upload];
        }, 201);
    }

    public function importUrl(ImportMediaUrlRequest $request): JsonResponse
    {
        if ($request->filled('brand_id') && ! $request->user()->tokenCan(Abilities::RESOURCES_WRITE)) {
            $this->audit($request, 'import_media_from_url', AuditLog::DENIED, 'media', null, detail: 'Falta el permiso '.Abilities::RESOURCES_WRITE);
            abort(403, 'Falta el permiso '.Abilities::RESOURCES_WRITE.'.');
        }

        // UnsafeUrlException (UrlGuard) es un InvalidArgumentException: `respond()` lo traduce a 422.
        return $this->respond($request, 'import_media_from_url', 'media', null, function () use ($request) {
            $asset = $this->uploads->importFromUrl($request->user(), $request->validated('url'), $request->destination());

            return ['id' => $asset->uuid, 'asset' => MediaListing::present($asset)];
        }, 202);
    }

    /** Subida del binario con el disco local (en R2/S3 se sube directo a las URLs prefirmadas). */
    public function upload(Request $request, string $asset): JsonResponse
    {
        $asset = $this->listing->owned($request->user(), $asset);
        $stream = $request->getContent(true);

        try {
            return $this->respond($request, 'upload_media', 'media', $asset->id, fn () => ['id' => $asset->uuid, 'asset' => MediaListing::present($this->uploads->receiveLocal($asset, $stream))]);
        } finally {
            is_resource($stream) && fclose($stream);
        }
    }

    /** Cierra la subida (multipart) y extrae los metadatos; con un fichero no valido responde 422 con el asset y el motivo. */
    public function complete(CompleteMediaRequest $request): JsonResponse
    {
        $asset = $request->media();
        $data = $request->validated();

        $response = $this->respond($request, 'complete_media_upload', 'media', $asset->id, function () use ($asset, $data) {
            $done = $this->uploads->completeClientUpload($asset, $data['parts'] ?? []);

            return ['id' => $done->uuid, 'asset' => MediaListing::present($done)];
        });

        $done = $response->getData(true)['asset'] ?? null;

        return $done !== null && ($done['status'] ?? null) !== MediaAsset::STATUS_READY ? response()->json($response->getData(true) + ['message' => $done['error'] ?? 'El fichero no es válido.'], 422) : $response;
    }

    public function destroy(DestroyMediaRequest $request): JsonResponse
    {
        $asset = $request->media();
        $data = $request->validated();
        $brand = null;
        if (isset($data['brand_id'])) {
            if (! $request->user()->tokenCan('designs:write')) {
                $this->audit($request, 'delete_media', AuditLog::DENIED, 'media', $asset->id, detail: 'Falta el permiso designs:write');
                abort(403, 'Falta el permiso designs:write.');
            }
            $brand = $this->recordBrand($request, $this->uploads->brandFor($request->user(), $data['brand_id']));
        }

        return $this->respond($request, 'delete_media', 'media', $asset->id, function () use ($asset, $brand) {
            $this->uploads->delete($asset, $brand);

            return ['id' => $asset->uuid, 'deleted' => true];
        });
    }
}
