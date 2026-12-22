<?php

namespace App\Services\Studio;

use App\Exceptions\PostValidationException;
use App\Http\Requests\PostRequest;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\Studio\Design;
use App\Models\Studio\DesignExport;
use App\Models\Studio\DesignRevision;
use App\Models\User;
use App\Services\PostService;
use App\Support\Ownership;
use App\Support\PublicId;
use Carbon\CarbonInterface;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StudioExports
{
    public const PUBLIC_COLUMNS = ['id', 'uuid', 'user_id', 'brand_id', 'design_id', 'revision', 'format', 'pages', 'media_ids', 'options', 'status', 'error', 'disk', 'path', 'ready_at', 'file_expired_at', 'render_progress', 'created_at', 'updated_at'];

    public function __construct(
        private readonly StudioService $studio,
        private readonly StudioAssets $assets,
        private readonly PostService $posts,
        private readonly StudioPostMedia $postMedia,
        private readonly StudioFrames $frames,
    ) {}

    /** Register files already processed by MediaUploadService; a browser declaration alone cannot mark a new asset ready. */
    public function register(User $user, Design $design, array $data): DesignExport
    {
        $design = $this->studio->owned($user, $design);
        $data = Validator::make($data, [
            'revision' => ['required', 'integer', 'min:1'],
            'format' => ['required', Rule::in(['png', 'jpeg', 'webp'])],
            'pages' => ['required', 'array', 'min:1', 'max:100'], 'pages.*' => ['required', 'string', 'max:64', 'distinct'],
            'media_ids' => ['required', 'array', 'min:1', 'max:100'], 'media_ids.*' => ['required', PublicId::FORMAT, 'distinct'],
            'frame_times' => ['sometimes', 'array', 'max:100'],
            'scale' => ['sometimes', 'numeric', 'min:0.1', 'max:4'], 'transparent' => ['sometimes', 'boolean'], 'quality' => ['sometimes', 'numeric', 'min:0.1', 'max:1'],
        ])->validate();
        $revision = $this->revision($user, $design, (int) $data['revision']);
        $pages = $data['pages'];
        $ids = $data['media_ids'];
        $pageIds = array_column($revision->document['pages'], 'id');
        if (! array_is_list($pages) || ! array_is_list($ids) || count($pages) !== count($ids) || array_diff($pages, $pageIds) !== []) {
            throw ValidationException::withMessages(['pages' => ['Selecciona páginas existentes y un archivo por página, en el mismo orden.']]);
        }
        $frameTimes = $this->frames->validate($revision->document, $pages, $data['frame_times'] ?? []);
        $frameOptions = array_key_exists('frame_times', $data) ? ['frame_times' => $frameTimes] : [];
        $scale = (float) ($data['scale'] ?? 1);
        $width = (int) round($revision->document['width'] * $scale);
        $height = (int) round($revision->document['height'] * $scale);
        if ($width * $height > 64000000 || $width > 16000 || $height > 16000) {
            throw ValidationException::withMessages(['scale' => ['La exportación supera el tamaño seguro de 64 megapíxeles y 16000 píxeles por lado.']]);
        }
        $mime = ['png' => 'image/png', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'][$data['format']];

        return DB::transaction(function () use ($user, $ids, $mime, $width, $height, $design, $data, $pages, $frameOptions) {
            $media = MediaAsset::ownedBy($user->id)->whereIn('uuid', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('uuid');
            foreach ($ids as $id) {
                $asset = $media->get($id);
                if (! $asset || ! $asset->isReady() || $asset->kind !== 'image' || $asset->mime !== $mime || $asset->width !== $width || $asset->height !== $height) {
                    throw ValidationException::withMessages(['media_ids' => ['Cada archivo debe ser propio, estar listo y coincidir con el formato y dimensiones de la revisión exportada.']]);
                }
            }

            return DesignExport::create(['user_id' => $user->id, 'brand_id' => $design->brand_id, 'design_id' => $design->id,
                'revision' => (int) $data['revision'], 'format' => $data['format'], 'pages' => $pages, 'media_ids' => $ids,
                'options' => ['scale' => (float) ($data['scale'] ?? 1), 'transparent' => (bool) ($data['transparent'] ?? false), 'quality' => (float) ($data['quality'] ?? 1)] + $frameOptions, 'status' => 'ready']);
        }, attempts: 3);
    }

    public function list(User $user, Design $design): Collection
    {
        $design = $this->studio->owned($user, $design);

        return DesignExport::ownedBy($user->id)->select(self::PUBLIC_COLUMNS)->where('design_id', $design->id)->latest('id')->get();
    }

    public function owned(User $user, DesignExport $export): DesignExport
    {
        $current = DesignExport::ownedBy($user->id)->select(self::PUBLIC_COLUMNS)->findOrFail($export->id);
        Ownership::ensure(Brand::ownedBy($user->id)->whereKey($current->brand_id)->exists());

        return $current;
    }

    public function paginated(User $user, Design $design, int $page = 1, int $perPage = 50): LengthAwarePaginator
    {
        $design = $this->studio->owned($user, $design);
        Validator::make(['page' => $page, 'per_page' => $perPage], ['page' => ['integer', 'min:1'], 'per_page' => ['integer', 'min:1', 'max:100']])->validate();

        return DesignExport::ownedBy($user->id)->where('design_id', $design->id)
            ->latest('id')->paginate($perPage, self::PUBLIC_COLUMNS, 'page', $page);
    }

    public function pageMetadata(LengthAwarePaginator $page): array
    {
        return ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(),
            'total' => $page->total(), 'has_more' => $page->hasMorePages()];
    }

    public function revision(User $user, Design $design, int $revision): DesignRevision
    {
        $design = $this->studio->owned($user, $design);
        $snapshot = DesignRevision::ownedBy($user->id)->where('design_id', $design->id)->where('revision', $revision)->first();
        if (! $snapshot) {
            // Una revisión anterior a la vigente que ya no existe se fusionó (autoguardado) o se podó: el diseño cambió desde que el
            // cliente lo abrió, es un conflicto (409) y no un dato inválido. Una revisión inventada o futura sigue siendo 422.
            if ($revision >= 1 && $revision < $design->revision) {
                $last = DesignRevision::withoutUserScope()->where('design_id', $design->id)->where('revision', $design->revision)->first();
                $by = $last?->author_id !== null ? User::query()->whereKey($last->author_id)->value('name') : null;

                throw new StudioDesignConflict($design->revision, $by, 'El diseño ha cambiado desde que lo abriste');
            }

            throw ValidationException::withMessages(['revision' => ['La revisión indicada no existe en este diseño.']]);
        }

        return $snapshot;
    }

    public function present(User $user, DesignExport $export): array
    {
        $current = $this->owned($user, $export);

        return $this->presentMany($user, new Collection([$current]))[0];
    }

    /** Validate the collection once; callers must never re-query every row during history polling. */
    public function presentMany(User $user, Collection $exports): array
    {
        Ownership::assertAll($exports, $user);
        $brands = $exports->pluck('brand_id')->unique()->values();
        $brandUuids = Brand::ownedBy($user->id)->whereIn('id', $brands)->pluck('uuid', 'id');
        Ownership::ensure($brandUuids->count() === $brands->count());
        $designUuids = Design::ownedBy($user->id)->withTrashed()->whereIn('id', $exports->pluck('design_id'))->pluck('uuid', 'id');
        $mediaUuids = MediaAsset::ownedBy($user->id)->whereIn('uuid', $exports->pluck('media_ids')->flatten()->filter()->unique())->pluck('uuid')->flip();

        $days = DesignExport::downloadDays();
        $downloadable = $days > 0 ? $exports->where('status', 'ready')->whereNotNull('path')->pluck('id') : collect();
        $expiring = $downloadable->isEmpty() ? collect() : DesignExport::ownedBy($user->id)->whereKey($downloadable)->recoverable()->pluck('id')->flip();

        return $exports->map(function (DesignExport $export) use ($user, $brandUuids, $designUuids, $mediaUuids, $expiring, $days) {
            $expiresAt = $expiring->has($export->id) ? $export->ready_at->addDays($days) : null;
            $media = collect($export->media_ids);
            $notice = $export->downloadNotice($expiresAt, $media->isNotEmpty() && $media->every(fn ($id) => $mediaUuids->has($id)));

            return $this->serialize($user, $export, $brandUuids[$export->brand_id], $designUuids[$export->design_id] ?? null, $mediaUuids->all())
                + $this->download($user, $export, $expiresAt, $notice);
        })->all();
    }

    private function serialize(User $user, DesignExport $current, string $brandUuid, ?string $designUuid, array $mediaUuids): array
    {
        return $current->only(['revision', 'format', 'pages', 'options', 'status', 'error', 'created_at', 'updated_at']) + [
            'id' => $current->uuid, 'brand_id' => $brandUuid, 'design_id' => $designUuid,
            'media_ids' => $current->media_ids === null ? null : array_values(array_filter($current->media_ids, fn ($id) => isset($mediaUuids[$id]))),
            'progress' => $current->render_progress,
            'can_cancel' => $current->render_progress !== null && in_array($current->format, ['mp4', 'gif'], true) && in_array($current->status, ['pending', 'processing'], true),
            'can_retry' => $current->render_progress !== null && in_array($current->format, ['mp4', 'gif'], true) && in_array($current->status, ['failed', 'cancelled'], true),
        ];
    }

    /** @return array{download_url: ?string, download_expires_at: ?CarbonInterface, download_notice: ?string} */
    private function download(User $user, DesignExport $export, ?CarbonInterface $expiresAt, ?string $notice): array
    {
        $available = $notice === null && $export->status === 'ready' && $export->disk === 'local' && $export->path;

        return [
            'download_url' => $available
                ? URL::temporarySignedRoute('studio.exports.download', now()->addMinutes(10), ['export' => $export->uuid, 'owner' => $user->uuid]) : null,
            'download_expires_at' => $available ? $expiresAt : null,
            'download_notice' => $notice,
        ];
    }

    private function readyMedia(User $user, DesignExport $export): Collection
    {
        $ids = $export->media_ids ?? [];
        $media = MediaAsset::ownedBy($user)->whereIn('uuid', $ids)->where('status', MediaAsset::STATUS_READY)->orderBy('id')->get();
        Ownership::ensure($media->count() === count($ids));

        return $media;
    }

    public function saveResources(User $user, DesignExport $export): void
    {
        $export = $this->owned($user, $export);
        if ($export->status !== 'ready' || empty($export->media_ids)) {
            throw ValidationException::withMessages(['export' => ['La exportación aún no contiene archivos listos para guardar.']]);
        }
        $brand = Brand::ownedBy($user)->findOrFail($export->brand_id);
        DB::transaction(function () use ($user, $brand, $export) {
            foreach ($this->readyMedia($user, $export) as $asset) {
                $this->assets->attach($user, $brand, $asset->id);
            }
        }, attempts: 3);
    }

    public function createWebPost(User $user, DesignExport $export, array $data): Post
    {
        $data = PublicId::resolveFields($data, Post::ownedBy($user), ['post_id']);

        return $this->createPost($user, $export, PostRequest::internalPayload($user, $data));
    }

    public function sourcePost(User $user, Design $design, string $postId): ?string
    {
        return Post::ownedBy($user)->where('brand_id', $design->brand_id)->where('uuid', $postId)
            ->whereHas('designExport', fn ($query) => $query->where('design_id', $design->id)->where('brand_id', $design->brand_id))
            ->value('uuid');
    }

    /** Crea un borrador con los archivos de la exportación (o los cambia en uno existente). `scheduled_at` es solo la fecha propuesta: nunca lo programa. */
    public function createPost(User $user, DesignExport $export, array $data = []): Post
    {
        $export = $this->owned($user, $export);
        if ($export->status !== 'ready' || empty($export->media_ids) || ! in_array($export->format, ['png', 'jpeg', 'webp', 'mp4', 'gif'], true)) {
            throw ValidationException::withMessages(['export' => ['La exportación todavía no contiene archivos publicables listos.']]);
        }
        $brand = Brand::ownedBy($user->id)->findOrFail($export->brand_id);
        $this->readyMedia($user, $export);
        $data = Validator::make($data, [
            'text' => ['missing_with:post_id', 'nullable', 'string', 'max:100000'],
            'targets' => ['missing_with:post_id', 'array'],
            'scheduled_at' => ['missing_with:post_id', 'nullable', 'date'],
            'post_id' => ['sometimes', 'required', 'integer', 'min:1'],
        ])->validate();
        $source = isset($data['post_id'])
            ? Post::ownedBy($user->id)->where('brand_id', $export->brand_id)->findOrFail($data['post_id'])
            : null;
        try {
            return DB::transaction(function () use ($user, $brand, $export, $data, $source): Post {
                $current = DesignExport::ownedBy($user->id)->lockForUpdate()->findOrFail($export->id);
                if ($source !== null) {
                    return $this->postMedia->replace($user, $current, $source);
                }

                return $this->posts->create($user, $brand, [
                    'text' => $data['text'] ?? null, 'schedule' => false, 'scheduled_at' => $data['scheduled_at'] ?? null,
                    'media' => DesignExport::internalMediaIds($user->id, $current->media_ids), 'targets' => $data['targets'] ?? [],
                ], sourceExport: $current);
            });
        } catch (PostValidationException $e) {
            throw ValidationException::withMessages($e->errors());
        }
    }
}
