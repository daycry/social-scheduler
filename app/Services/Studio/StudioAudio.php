<?php

namespace App\Services\Studio;

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use App\Services\MediaStorage;
use App\Services\MediaUploadService;
use App\Support\Ownership;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class StudioAudio
{
    public const MIMES = ['audio/mpeg', 'audio/wav', 'audio/x-wav', 'audio/mp4', 'audio/x-m4a', 'audio/aac', 'audio/ogg'];

    public function __construct(
        private readonly MediaUploadService $uploads,
        private readonly StudioAssets $assets,
        private readonly MediaStorage $storage,
        private readonly StudioUrlImport $urlImport,
        private readonly StudioAudioFiles $files,
    ) {}

    public function start(User $user, Brand $brand, array $input, bool $api = false): array
    {
        $this->assets->assertBrand($user, $brand);
        if (array_diff(array_keys($input), ['name', 'mime', 'size'])) {
            throw ValidationException::withMessages(['audio' => ['Indica solo nombre, MIME y tamaño; el archivo se transfiere como binario.']]);
        }
        $data = Validator::make($input, ['name' => ['required', 'string', 'max:255'], 'mime' => ['required', Rule::in(self::MIMES)],
            'size' => ['required', 'integer', 'min:1', 'max:'.StudioAudioProbe::maxBytes()]])->validate();
        $mime = self::canonicalMime($data['mime']);
        try {
            $result = $this->uploads->initiate($user, $data['name'], $mime, (int) $data['size'], allowAudio: true);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['audio' => [$e->getMessage()]]);
        }
        $asset = $result['asset'];
        try {
            $this->register($user, $brand, $asset);
        } catch (Throwable $e) {
            $this->uploads->delete($asset);
            throw $e;
        }
        $upload = $result['upload'];
        if ($upload['mode'] === 'local') {
            $upload['url'] = route(($api ? 'api.' : '').'studio.audio.upload', ['brand' => $brand->uuid, 'media' => $asset->uuid], absolute: false);
            $upload['headers'] = ['Content-Type' => $mime];
        }

        return ['asset' => $this->present($brand, $asset, $api), 'upload' => $upload,
            'complete_url' => route(($api ? 'api.' : '').'studio.audio.complete', ['brand' => $brand->uuid, 'media' => $asset->uuid], absolute: false)];
    }

    public function importFromUrl(User $user, Brand $brand, string $url, ?string $name = null): MediaAsset
    {
        $this->assets->assertBrand($user, $brand);

        return $this->urlImport->run($user, $url, StudioAudioProbe::maxBytes(),
            fn (array $file): MediaAsset => $this->registerImported($user, $brand, $file, $name));
    }

    /** @param  array{path: string, name: string, mime: ?string, size: int}  $file */
    private function registerImported(User $user, Brand $brand, array $file, ?string $name): MediaAsset
    {
        $mime = self::importMime($file['path'], $file['mime']);
        $stream = @fopen($file['path'], 'rb');
        if ($stream === false) {
            throw ValidationException::withMessages(['audio' => ['No se pudo leer el audio descargado; inténtalo de nuevo.']]);
        }

        try {
            $asset = $this->uploads->prepareUpload($user, $name ?? $file['name'], $mime, $file['size'], allowAudio: true);
            $this->uploads->saveReserved($user, $asset);
            try {
                return $this->files->locked($asset, function () use ($user, $brand, $asset, $stream): MediaAsset {
                    $this->register($user, $brand, $asset);
                    $this->files->stageImported($asset, $stream);
                    $asset = $this->uploads->finalize($asset);
                    if (! $asset->isReady()) {
                        throw ValidationException::withMessages(['audio' => [$asset->error]]);
                    }

                    return $asset;
                });
            } catch (Throwable $e) {
                try {
                    $this->uploads->delete($asset);
                } catch (Throwable $cleanup) {
                    report($cleanup);
                }
                throw $e;
            }
        } catch (StudioAudioProbeUnavailable $e) {
            throw ValidationException::withMessages(['audio' => [$e->getMessage()]]);
        } finally {
            fclose($stream);
        }
    }

    private function register(User $user, Brand $brand, MediaAsset $asset): void
    {
        StudioAsset::create(['user_id' => $user->id, 'brand_id' => $brand->id, 'media_asset_id' => $asset->id]);
    }

    public static function canonicalMime(string $mime): string
    {
        return match ($mime) {
            'audio/x-wav' => 'audio/wav',
            'audio/x-m4a' => 'audio/mp4',
            default => $mime,
        };
    }

    private static function importMime(string $path, ?string $header): string
    {
        $detected = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        foreach ([$detected, $header] as $mime) {
            // FFprobe comprueba las pistas del contenedor MP4 y rechaza las de vídeo.
            $mime = match ($mime) {
                'video/mp4' => 'audio/mp4',
                'application/ogg' => 'audio/ogg',
                default => $mime,
            };
            if (in_array($mime, self::MIMES, true)) {
                return self::canonicalMime($mime);
            }
        }

        throw ValidationException::withMessages(['audio' => ['La URL no devolvió audio válido. Usa un archivo MP3, WAV, M4A, AAC u Ogg.']]);
    }

    public function present(Brand $brand, MediaAsset $asset, bool $api = false): array
    {
        $data = $asset->toPublicArray();
        $data['audio_codec'] = $asset->audio_codec;
        if ($data['preview_url'] !== null) {
            $data['preview_url'] = route(($api ? 'api.' : '').'studio.assets.file', ['brand' => $brand->uuid, 'media' => $asset->uuid], absolute: false);
        }

        return $data;
    }

    public function listing(User $user, Brand $brand, array $filters = [], bool $api = false): array
    {
        $this->assets->assertBrand($user, $brand);
        $filters = Validator::make($filters, ['query' => ['sometimes', 'nullable', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']])->validate();
        $query = MediaAsset::ownedBy($user)->select('media_assets.*')->join('studio_assets', 'studio_assets.media_asset_id', '=', 'media_assets.id')
            ->where('studio_assets.user_id', $user->id)->where('studio_assets.brand_id', $brand->id)
            ->where('media_assets.kind', MediaAsset::KIND_AUDIO)->where('media_assets.status', MediaAsset::STATUS_READY);
        if (filled($filters['query'] ?? null)) {
            $query->whereLikeEscaped('media_assets.original_name', trim($filters['query']));
        }
        $page = $query->orderByDesc('media_assets.id')->paginate($filters['per_page'] ?? 20, ['media_assets.*'], 'page', $filters['page'] ?? 1);

        return ['assets' => $page->getCollection()->map(fn ($asset) => $this->present($brand, $asset, $api))->values()->all(),
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(),
                'total' => $page->total(), 'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null]];
    }

    public function owned(User $user, Brand $brand, int $media): MediaAsset
    {
        $this->assets->assertBrand($user, $brand);
        $link = StudioAsset::ownedBy($user->id)->where('brand_id', $brand->id)
            ->where('media_asset_id', $media)->with('media')->firstOrFail();
        Ownership::assert($link->media, $user);
        Ownership::ensure($link->media->kind === MediaAsset::KIND_AUDIO);

        return $link->media;
    }

    /** The incoming binary is streamed to a bounded staging file, never materialized as a PHP string. */
    public function uploadLocal(User $user, Brand $brand, int $media, mixed $stream): MediaAsset
    {
        $asset = $this->owned($user, $brand, $media);
        abort_if($this->storage->isS3() || $asset->disk !== $this->storage->diskName(), 404);
        abort_unless(is_resource($stream), 400, 'Falta el archivo binario.');

        return $this->files->locked($asset, function () use ($user, $brand, $media, $stream): MediaAsset {
            $asset = $this->owned($user, $brand, $media);

            return $this->files->receiveLocal($asset, $stream);
        });
    }

    public function complete(User $user, Brand $brand, int $media, array $input): MediaAsset
    {
        $asset = $this->owned($user, $brand, $media);
        if (array_diff(array_keys($input), ['parts'])) {
            throw ValidationException::withMessages(['parts' => ['Solo se admite la lista de partes subidas.']]);
        }
        $data = Validator::make($input, ['parts' => ['sometimes', 'array', 'max:10000'], 'parts.*' => ['array:number,etag'],
            'parts.*.number' => ['required', 'integer', 'distinct', 'min:1', 'max:10000'], 'parts.*.etag' => ['required', 'string', 'max:200']])->validate();

        return $this->files->locked($asset, function () use ($user, $brand, $media, $data): MediaAsset {
            $fresh = $this->owned($user, $brand, $media);
            if ($fresh->isReady()) {
                return $fresh;
            }
            abort_unless($fresh->status === MediaAsset::STATUS_PENDING, 422, 'El audio no es válido; inicia otra subida.');
            abort_unless($fresh->disk === $this->storage->diskName(), 409, 'El almacenamiento de esta subida cambió.');
            try {
                return $this->uploads->complete($fresh, $data['parts'] ?? [], timeout: 20);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['parts' => [$e->getMessage()]]);
            }
        });
    }
}
