<?php

namespace App\Models;

use App\Enums\PostStatus;
use App\Jobs\GenerateMediaThumbnail;
use App\Models\Concerns\BelongsToUser;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Studio\BrandKit;
use App\Models\Studio\StudioAsset;
use App\Scopes\UserScope;
use App\Services\Media\ResourceUsage;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Fichero de media subido por un usuario (directo navegador -> R2). Guarda metadatos para validarlo
 * por red/tipo (T-18) y la URL accesible por Meta/TikTok.
 */
class MediaAsset extends Model
{
    use BelongsToUser, HasFactory;
    use HasPublicUuid;

    public const STATUS_PENDING = 'pendiente';

    public const STATUS_READY = 'listo';

    public const STATUS_INVALID = 'invalido';

    public const SOURCE_UPLOAD = 'upload';

    public const SOURCE_URL = 'url';

    public const SOURCE_DRIVE = 'drive';

    public const SOURCE_GIPHY = 'giphy';

    public const SOURCE_CANVA = 'canva';

    public const KIND_IMAGE = 'image';

    public const KIND_VIDEO = 'video';

    public const KIND_AUDIO = 'audio';

    /** Documento PDF (T-27): se guarda, se ve y se descarga, pero NO es media publicable en redes. */
    public const KIND_PDF = 'pdf';

    protected $fillable = [
        'disk', 'path', 'original_name', 'mime', 'kind', 'declared_size', 'size', 'width', 'height',
        'duration', 'fps', 'codec', 'audio_codec', 'status', 'upload_id', 'error', 'source', 'source_ref', 'import_state',
    ];

    protected $attributes = ['source' => self::SOURCE_UPLOAD];

    protected $hidden = ['upload_id', 'source_ref', 'import_state', 'origin'];

    protected function casts(): array
    {
        return [
            'declared_size' => 'integer',
            'size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'duration' => 'float',
            'fps' => 'float',
            'import_state' => 'array',
            'origin' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updated(function (self $asset) {
            if ($asset->wasChanged('status') && $asset->isReady() && in_array($asset->kind, [self::KIND_IMAGE, self::KIND_VIDEO], true)) {
                GenerateMediaThumbnail::dispatch($asset->id)->afterCommit();
            }
        });
    }

    public function thumbnailPath(): string
    {
        return "media-thumbnails/{$this->user_id}/{$this->uuid}.jpg";
    }

    public function thumbnailUrl(?Brand $brand = null): ?string
    {
        if (! $this->isReady() || $this->thumbnail_etag === null) {
            return null;
        }

        return $brand === null ? route('media.thumbnail', $this, absolute: false)
            : route('studio.assets.thumbnail', [$brand->uuid, $this->uuid], absolute: false);
    }

    public function posts(): BelongsToMany
    {
        return $this->belongsToMany(Post::class, 'post_media')->withoutGlobalScope(UserScope::class);
    }

    /** Motivo legible por el que no se puede borrar (`null` = libre). */
    public function usageReason(?Brand $fromBrand = null): ?string
    {
        $reason = $this->brandKitUsageReason() ?? app(ResourceUsage::class)->deletionReason($this);
        if ($reason !== null) {
            return $reason;
        }
        if ($fromBrand !== null) {
            $other = Brand::ownedBy($this->user_id)->whereKeyNot($fromBrand->id)
                ->whereIn('id', StudioAsset::ownedBy($this->user_id)->where('media_asset_id', $this->id)->select('brand_id'))
                ->orderBy('id')->value('name');

            return $other !== null ? "Esta imagen está vinculada a Recursos de otra marca («{$other}»)." : null;
        }

        return StudioAsset::withoutUserScope()->where('media_asset_id', $this->id)->exists() ? 'El archivo está vinculado a Recursos del Estudio.' : null;
    }

    private function brandKitUsageReason(): ?string
    {
        $kits = BrandKit::ownedBy($this->user_id);
        $brands = Brand::ownedBy($this->user_id)->orderBy('id');
        $watermark = (clone $brands)->whereIn('id', (clone $kits)->where('watermark->logo_id', $this->uuid)->select('brand_id'))->value('name');
        if ($watermark !== null) {
            return "Esta imagen es el logotipo y la marca de agua de la marca «{$watermark}» en Identidad. Quítala de Identidad antes de borrarla.";
        }
        $logo = $brands->whereIn('id', $kits->whereJsonContains('logos', $this->uuid)->select('brand_id'))->value('name');

        return $logo !== null ? "Esta imagen es el logotipo de la marca «{$logo}» en Identidad. Quítala de Identidad antes de borrarla." : null;
    }

    /**
     * Suelta las referencias de lo YA publicado (el historial no necesita el archivo; sin esto la FK restrict impediría borrarlo):
     * quita la fila si es su archivo y deja la portada en null. Sin recorrer filas.
     */
    public function releasePublishedMedia(): void
    {
        $published = PostStatus::Published->value;
        $targets = DB::table('post_targets')->where('status', $published)->select('id');
        DB::table('post_target_media')->where('media_asset_id', $this->id)->whereIn('post_target_id', $targets)->delete();
        DB::table('post_target_media')->where('cover_id', $this->id)->whereIn('post_target_id', $targets)->update(['cover_id' => null]);
        DB::table('post_media')->where('media_asset_id', $this->id)
            ->whereIn('post_id', DB::table('posts')->where('status', $published)->whereNull('deleted_at')->select('id'))->delete();
    }

    public function isVideo(): bool
    {
        return $this->kind === self::KIND_VIDEO;
    }

    public function isPdf(): bool
    {
        return $this->kind === self::KIND_PDF;
    }

    /**
     * Lista y con fichero: en disco local se comprueba que exista (un `stat`), para no ofrecer una vista previa rota; en R2 se
     * da por presente (comprobarlo seria una peticion por asset en cada listado).
     */
    public function previewable(): bool
    {
        if (! $this->isReady() || $this->disk === null || $this->path === null) {
            return false;
        }

        $disk = Storage::disk($this->disk);

        return $disk instanceof AwsS3V3Adapter || $disk->exists($this->path);
    }

    public function isReady(): bool
    {
        return $this->status === self::STATUS_READY;
    }

    /** URL temporal firmada que las redes pueden descargar (Meta, TikTok PULL_FROM_URL). */
    public function publicUrl(?int $minutes = null): string
    {
        return Storage::disk($this->disk)->temporaryUrl(
            $this->path,
            now()->addMinutes($minutes ?? (int) config('media.public_url_ttl', 720)),
        );
    }

    /** URL temporal firmada que fuerza la DESCARGA como adjunto (R2/S3 la sirve en linea si no se le pide `attachment`). */
    public function downloadUrl(int $minutes = 30): string
    {
        return Storage::disk($this->disk)->temporaryUrl($this->path, now()->addMinutes($minutes), [
            'ResponseContentDisposition' => $this->downloadDisposition(),
            'ResponseCacheControl' => 'private, no-store',
            'ResponseContentType' => $this->mime,
        ]);
    }

    public function downloadDisposition(): string
    {
        $name = preg_replace('~[\x00-\x1f\x7f/\\\\]~', '_', $this->original_name);
        $name = $name !== '' ? $name : 'archivo';
        $fallback = str_replace('%', '', Str::ascii($name));

        return HeaderUtils::makeDisposition('attachment', $name, $fallback !== '' ? $fallback : 'archivo');
    }

    /** Campos seguros para el navegador. */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->uuid,
            'name' => $this->original_name,
            'kind' => $this->kind,
            'mime' => $this->mime,
            'size' => $this->size ?? $this->declared_size,
            'width' => $this->width,
            'height' => $this->height,
            'duration' => $this->duration,
            'fps' => $this->fps,
            'status' => $this->status,
            'error' => $this->error,
            'source' => $this->source,
            // Origen explicito de un recurso importado de Canva (T-16): id del diseño y enlace, nada mas.
            'origin' => $this->source === self::SOURCE_CANVA ? $this->publicOrigin() : null,
            // Progreso de una importacion remota (barra de progreso). Nunca la URL, el validador ni el resto de `import_state`.
            'bytes' => $this->import_state['bytes'] ?? null,
            'total' => $this->import_state['total'] ?? null,
            // Latido: pasadas que el worker ha EMPEZADO; la UI lo usa (junto a `bytes`) para distinguir «cola parada» de una pasada larga.
            'runs' => $this->import_state['runs'] ?? null,
            // Para previsualizar la media ya guardada (post reabierto, creado por MCP, elegido de la biblioteca): solo para su dueño.
            'preview_url' => $this->previewable() ? route('media.file', $this, absolute: false) : null,
            'thumbnail_url' => $this->thumbnailUrl(),
            'thumbnail_pending' => $this->isReady() && in_array($this->kind, [self::KIND_IMAGE, self::KIND_VIDEO], true) && $this->thumbnail_etag === null && $this->thumbnail_failed_at === null,
            'download_url' => $this->previewable() ? route('media.download', $this, absolute: false) : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /** @return array{provider: string, label: string, design_id: ?string, url: ?string, title: ?string}|null */
    public function publicOrigin(): ?array
    {
        $origin = (array) $this->origin;
        if (($origin['provider'] ?? null) !== 'canva') {
            return null;
        }

        return [
            'provider' => 'canva', 'label' => 'Canva',
            'design_id' => is_string($origin['design_id'] ?? null) ? $origin['design_id'] : null,
            'url' => is_string($origin['url'] ?? null) ? $origin['url'] : null,
            'title' => is_string($origin['title'] ?? null) ? $origin['title'] : null,
        ];
    }
}
