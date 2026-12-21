<?php

namespace App\Models\Studio;

use App\Models\Concerns\BelongsToUser;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\PrunesByAge;
use App\Models\MediaAsset;
use App\Scopes\UserScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class DesignExport extends Model
{
    use BelongsToUser;
    use HasPublicUuid;
    use PrunesByAge;

    protected static function retentionKey(): string
    {
        return 'studio_design_exports_days';
    }

    protected static function pruneScope(Builder $query): Builder
    {
        return $query->whereIn('status', ['failed', 'cancelled'])->whereNull('path');
    }

    public const DOWNLOAD_EXPIRED = 'El archivo de descarga ha caducado y ya no está disponible. Vuelve a exportar el diseño para descargarlo.';

    protected $table = 'studio_design_exports';

    protected $guarded = ['id'];

    protected $hidden = ['disk', 'path', 'render_state', 'render_progress', 'file_expired_at'];

    protected static function booted(): void
    {
        static::saved(function (self $export) {
            if (! $export->isDirty('media_ids') || (! $export->media_ids && ! $export->getOriginal('media_ids'))) {
                return;
            }
            $export->media()->sync(MediaAsset::ownedBy($export->user_id)->whereIn('uuid', $export->media_ids ?? [])->pluck('id'));
        });
    }

    public function media(): BelongsToMany
    {
        return $this->belongsToMany(MediaAsset::class, 'studio_export_resources', 'export_id', 'media_asset_id');
    }

    /** Las exportaciones listas anteriores a esta fecha ya no ofrecen descarga; null si no caducan. */
    public static function downloadLimit(): ?CarbonImmutable
    {
        $days = (int) config('studio.export.files_days');

        return $days > 0 ? CarbonImmutable::now()->subDays($days) : null;
    }

    public function downloadExpired(): bool
    {
        $limit = self::downloadLimit();

        return $this->status === 'ready' && ($this->file_expired_at !== null
            || ($this->path !== null && $limit !== null && $this->updated_at->lt($limit)));
    }

    /** Ordered foreign keys for relational post media operations. */
    public static function internalMediaIds(int $ownerId, array $uuids): array
    {
        $keys = MediaAsset::ownedBy($ownerId)->whereIn('uuid', $uuids)->pluck('id', 'uuid');

        return array_map(fn (string $uuid) => $keys[$uuid] ?? null, $uuids);
    }

    protected function casts(): array
    {
        return ['revision' => 'integer', 'pages' => 'array', 'media_ids' => 'array', 'options' => 'array', 'render_state' => 'array', 'render_progress' => 'array', 'file_expired_at' => 'immutable_datetime'];
    }

    public function design(): BelongsTo
    {
        return $this->belongsTo(Design::class)->withoutGlobalScope(UserScope::class)->withTrashed();
    }
}
