<?php

namespace App\Services\Studio;

use App\Jobs\Studio\RenderStudioPreview;
use App\Models\MediaAsset;
use App\Models\Studio\Design;
use App\Models\Studio\DesignExport;
use App\Models\Studio\DesignRevision;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class StudioPreview
{
    public const DEFAULT_SIDE = 1024;

    public const MAX_SIDE = 2048;

    private const EXPORT_MIMES = [
        'png' => 'image/png', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp',
        'mp4' => 'video/mp4', 'gif' => 'image/gif',
    ];

    private const QUEUE_WAIT_SECONDS = 300;

    private const RETRY_MESSAGE = 'La vista previa sigue en cola; vuelve a llamar en unos segundos';

    /** @return array{data: string, mime: string} */
    public function page(User $user, Design $design, ?string $pageId, ?int $revision, int $maxSide): array
    {
        $revision ??= $design->revision;
        $document = $this->document($design, $revision);
        $pageIds = array_column($document['pages'], 'id');
        $pageId ??= $pageIds[0];
        if (! in_array($pageId, $pageIds, true)) {
            throw ValidationException::withMessages(['page_id' => ['La página indicada no existe en la revisión.']]);
        }

        $catalogVersion = DB::table('brands')->where('id', $design->brand_id)->value('studio_font_catalog_version');

        return $this->waitFor($user, ['design_id' => (int) $design->id, 'revision' => $revision, 'page_id' => $pageId, 'max_side' => $maxSide,
            'font_catalog_version' => (int) $catalogVersion]);
    }

    /** @return array{data: string, mime: string} */
    public function export(User $user, DesignExport $export, ?int $atMs, int $maxSide): array
    {
        $atMs ??= in_array($export->format, ['mp4', 'gif'], true) ? 0 : null;
        $this->asset($user, $export, $atMs);

        return $this->waitFor($user, ['export_id' => (int) $export->id, 'at_ms' => $atMs, 'max_side' => $maxSide]);
    }

    public function document(Design $design, int $revision): array
    {
        if ($revision === $design->revision) {
            return $design->document;
        }

        return DesignRevision::ownedBy((int) $design->user_id)->where('design_id', $design->id)->where('revision', $revision)->value('document')
            ?? throw ValidationException::withMessages(['revision' => ['La revisión indicada ya no existe en este diseño.']]);
    }

    public function asset(User $user, DesignExport $export, ?int $atMs): MediaAsset
    {
        if ($export->status !== 'ready') {
            throw new StudioRenderFailure('La exportación debe estar en estado ready para previsualizarla.');
        }
        $mime = self::EXPORT_MIMES[$export->format] ?? throw new StudioRenderFailure('El formato de la exportación no admite vista previa. Usa PNG, JPEG, WebP, MP4 o GIF.');
        if ($atMs !== null && ! in_array($export->format, ['mp4', 'gif'], true)) {
            throw ValidationException::withMessages(['at_ms' => ['Solo está disponible para MP4 y GIF.']]);
        }

        $mediaId = $export->media_ids[0] ?? null;
        $asset = $mediaId === null ? null : MediaAsset::ownedBy($user->id)->where('uuid', $mediaId)->first();
        if (! $asset?->isReady() || $asset->mime !== $mime) {
            throw new StudioRenderFailure('El archivo de la exportación ya no está disponible.');
        }
        if ($atMs !== null && $asset->duration > 0 && $atMs / 1000 >= $asset->duration) {
            throw ValidationException::withMessages(['at_ms' => ['El instante debe ser anterior al final de la exportación.']]);
        }

        return $asset;
    }

    /** Reclama una sola ejecución del intento vigente, aunque la cola entregue dos veces el mismo mensaje. */
    public function claim(RenderStudioPreview $job): bool
    {
        $key = $this->pendingKey($job);

        return Cache::lock($key.':lock', 10)->block(2, function () use ($key, $job) {
            $pending = Cache::get($key);
            if (($pending['attempt'] ?? null) !== $job->attempt || $pending['started'] || now()->timestamp >= $job->startBy) {
                return false;
            }

            $pending['started'] = true;

            return Cache::put($key, $pending, $job->timeout + 15);
        });
    }

    /**
     * Guarda el resultado del intento vigente: la ruta de la imagen o el motivo del fallo.
     *
     * @param  array{path: string, mime: string}|array{error: string}|array{validation: array<string, list<string>>}  $result
     */
    public function complete(RenderStudioPreview $job, array $result, bool $onlyIfQueued = false): bool
    {
        $key = $this->pendingKey($job);

        return Cache::lock($key.':lock', 10)->block(2, function () use ($key, $job, $result, $onlyIfQueued): bool {
            $pending = Cache::get($key);
            if (($pending['attempt'] ?? null) !== $job->attempt || ($onlyIfQueued && $pending['started'])) {
                return false;
            }
            if (! Cache::put($this->resultKey($job), $result, isset($result['path']) ? StudioPreviewFiles::TTL_SECONDS : 30)) {
                throw new StudioRenderFailure('No se pudo guardar el resultado de la vista previa.');
            }
            Cache::forget($key);

            return true;
        });
    }

    /**
     * @param  array{design_id: int, revision: int, page_id: string, max_side: int}|array{export_id: int, at_ms: ?int, max_side: int}  $source
     * @return array{data: string, mime: string}
     */
    private function waitFor(User $user, array $source): array
    {
        $deadline = hrtime(true) + (int) config('studio.preview_wait_ms') * 1_000_000;
        $fingerprint = hash('sha256', serialize(['preview-files', $source]));
        $job = new RenderStudioPreview((int) $user->id, $source, $fingerprint, (string) Str::uuid(), now()->timestamp + self::QUEUE_WAIT_SECONDS);
        $key = $this->pendingKey($job);
        $resultKey = $this->resultKey($job);
        try {
            $state = Cache::lock($key.':lock', 10)->block(2, function () use ($key, $resultKey, $job, $fingerprint) {
                if (($result = Cache::get($resultKey)) !== null) {
                    if (! isset($result['path']) || Storage::disk('local')->exists($result['path'])) {
                        return $result;
                    }
                    Cache::forget($resultKey);
                }
                if (($pending = Cache::get($key)) !== null) {
                    if ($pending['fingerprint'] !== $fingerprint) {
                        throw new StudioRenderFailure('Ya tienes otra vista previa en curso; vuelve a llamar en unos segundos.');
                    }

                    return null;
                }
                if (! Cache::put($key, ['attempt' => $job->attempt, 'fingerprint' => $fingerprint, 'started' => false], self::QUEUE_WAIT_SECONDS)) {
                    throw new StudioRenderFailure('No se pudo reservar la vista previa en la cola.');
                }

                return $job;
            });
        } catch (LockTimeoutException $e) {
            throw new StudioRenderFailure(self::RETRY_MESSAGE, previous: $e);
        }

        if (is_array($state)) {
            return $this->image($state);
        }
        if ($state instanceof RenderStudioPreview) {
            try {
                Bus::dispatch($state);
            } catch (Throwable $e) {
                report($e);
                $message = 'No se pudo encolar la vista previa. Vuelve a llamar en unos segundos.';
                $this->complete($job, ['error' => $message], onlyIfQueued: true);
                throw new StudioRenderFailure($message, previous: $e);
            }
        }

        do {
            if (($result = Cache::get($resultKey)) !== null) {
                return $this->image($result);
            }
            $remaining = intdiv($deadline - hrtime(true), 1000);
            if ($remaining <= 0) {
                break;
            }
            usleep(min(250_000, $remaining));
        } while (true);

        throw new StudioRenderFailure(self::RETRY_MESSAGE);
    }

    private function image(array $result): array
    {
        if (isset($result['validation'])) {
            throw ValidationException::withMessages($result['validation']);
        }
        if (isset($result['error'])) {
            throw new StudioRenderFailure($result['error']);
        }

        return ['data' => Storage::disk('local')->get($result['path']) ?? throw new StudioRenderFailure(self::RETRY_MESSAGE), 'mime' => $result['mime']];
    }

    private function pendingKey(RenderStudioPreview $job): string
    {
        return 'studio:preview:pending:'.$job->userId;
    }

    private function resultKey(RenderStudioPreview $job): string
    {
        return 'studio:preview:result:'.$job->userId.':'.$job->fingerprint;
    }
}
