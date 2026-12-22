<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\MediaListing;
use App\Services\MediaUploadService;
use App\Services\Studio\StudioAudioProbeUnavailable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class MediaTransferController extends Controller
{
    public function __construct(private AuditLog $audit) {}

    public function download(string $asset, string $owner): BinaryFileResponse
    {
        [$user, $media] = $this->localTransfer($asset, $owner, 'download_media');
        $disk = Storage::disk($media->disk);
        if (! $media->isReady() || ! $disk->exists($media->path)) {
            $this->audit->record($user, 'download_media', AuditLog::DENIED, 'media', $media->id, channel: 'signed-url');
            abort(404, 'Recurso no encontrado.');
        }

        $response = response()->file($disk->path($media->path), [
            'Content-Type' => $media->mime,
            'Content-Disposition' => $media->downloadDisposition(),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
        ])->setPrivate();

        $this->audit->record($user, 'download_media', AuditLog::OK, 'media', $media->id, channel: 'signed-url');

        return $response;
    }

    public function upload(Request $request, string $asset, string $owner, MediaUploadService $uploads): JsonResponse
    {
        [$user, $media] = $this->localTransfer($asset, $owner, 'upload_media');
        $stream = $request->getContent(true);
        try {
            $media = $uploads->receiveLocal($media, $stream);
        } catch (ModelNotFoundException) {
            $this->audit->record($user, 'upload_media', AuditLog::DENIED, 'media', $media->uuid, 'HTTP 404', 'signed-url');
            abort(404, 'Recurso no encontrado.');
        } catch (HttpExceptionInterface $error) {
            $this->audit->record($user, 'upload_media', $error->getStatusCode() === 404 ? AuditLog::DENIED : AuditLog::ERROR,
                'media', $media->id, 'HTTP '.$error->getStatusCode(), 'signed-url');
            throw $error;
        } catch (StudioAudioProbeUnavailable $error) {
            $this->audit->record($user, 'upload_media', AuditLog::ERROR, 'media', $media->id, 'HTTP 503', 'signed-url');
            abort(503, $error->getMessage());
        } finally {
            is_resource($stream) && fclose($stream);
        }

        $result = ['id' => $media->uuid, 'asset' => MediaListing::present($media)];
        $this->audit->record($user, 'upload_media', $media->isReady() ? AuditLog::OK : AuditLog::ERROR, 'media', $media->id, channel: 'signed-url');

        return $media->isReady()
            ? response()->json($result)
            : response()->json($result + ['message' => $media->error ?? 'El archivo no es válido.'], 422);
    }

    /** @return array{User, MediaAsset} */
    private function localTransfer(string $asset, string $owner, string $action): array
    {
        $user = User::query()->where('uuid', $owner)->first();
        $media = $user === null ? null : MediaAsset::ownedBy($user)->where('uuid', $asset)->first();
        if (! $media?->disk || ! $media->path || Storage::disk($media->disk) instanceof AwsS3V3Adapter) {
            $this->audit->record($user, $action, AuditLog::DENIED, 'media', $asset, channel: 'signed-url');
            abort(404, 'Recurso no encontrado.');
        }
        if (! $user->hasVerifiedEmail()) {
            $this->audit->record($user, $action, AuditLog::DENIED, 'media', $media->id, channel: 'signed-url');
            abort(403, 'Verifica tu correo electrónico en la aplicación web antes de usar este enlace.');
        }

        return [$user, $media];
    }
}
