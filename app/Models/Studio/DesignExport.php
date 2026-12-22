<?php

namespace App\Models\Studio;

use App\Models\Concerns\BelongsToUser;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\PrunesByAge;
use App\Models\MediaAsset;
use App\Scopes\UserScope;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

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

    protected $table = 'studio_design_exports';

    protected $guarded = ['id'];

    protected $hidden = ['disk', 'path', 'render_state', 'render_progress', 'ready_at', 'file_expired_at'];

    protected static function booted(): void
    {
        // La descarga caduca desde aquí: `updated_at` cambia con cualquier otra edición de la fila.
        static::saving(function (self $export) {
            if ($export->status === 'ready' && $export->ready_at === null) {
                $export->ready_at = now();
            }
        });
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

    /** Días que se puede descargar una exportación lista; 0 si no caduca. */
    public static function downloadDays(): int
    {
        return max(0, (int) config('studio.export.files_days'));
    }

    /** Exportaciones con todos sus archivos en la biblioteca. */
    public function scopeInLibrary(Builder $query): Builder
    {
        // `exists` descarta también los `media_ids` nulos: sin él, la negación de este ámbito sería NULL y no los incluiría.
        return $query->whereExists(fn ($file) => $file->selectRaw('1')->from('studio_export_resources')->whereColumn('studio_export_resources.export_id', 'studio_design_exports.id'))
            ->whereJsonLength('media_ids', '=', DB::raw('(select count(*) from studio_export_resources where studio_export_resources.export_id = studio_design_exports.id)'));
    }

    /** Exportaciones cuyo archivo se puede volver a obtener sin la descarga: solo estas caducan. */
    public function scopeRecoverable(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->inLibrary()->orWhere(fn (Builder $q) => $q
            ->whereExists(fn ($design) => $design->selectRaw('1')->from('studio_designs')
                ->whereColumn('studio_designs.id', 'studio_design_exports.design_id')->whereNull('studio_designs.deleted_at'))
            ->whereExists(fn ($revision) => $revision->selectRaw('1')->from('studio_design_revisions')
                ->whereColumn('studio_design_revisions.design_id', 'studio_design_exports.design_id')
                ->whereColumn('studio_design_revisions.revision', 'studio_design_exports.revision'))));
    }

    /** Motivo de una descarga caducada; null si no se ha borrado ni ha vencido `$expiresAt`. */
    public function downloadNotice(?CarbonInterface $expiresAt, bool $inLibrary): ?string
    {
        if ($this->file_expired_at === null && ! $expiresAt?->isPast()) {
            return null;
        }

        return 'La descarga ha caducado. '.($inLibrary ? 'El archivo sigue en Recursos.' : 'Vuelve a exportar el diseño para obtener el archivo.');
    }

    /** Ordered foreign keys for relational post media operations. */
    public static function internalMediaIds(int $ownerId, array $uuids): array
    {
        $keys = MediaAsset::ownedBy($ownerId)->whereIn('uuid', $uuids)->pluck('id', 'uuid');

        return array_map(fn (string $uuid) => $keys[$uuid] ?? null, $uuids);
    }

    protected function casts(): array
    {
        return ['revision' => 'integer', 'pages' => 'array', 'media_ids' => 'array', 'options' => 'array', 'render_state' => 'array', 'render_progress' => 'array', 'ready_at' => 'immutable_datetime', 'file_expired_at' => 'immutable_datetime'];
    }

    public function design(): BelongsTo
    {
        return $this->belongsTo(Design::class)->withoutGlobalScope(UserScope::class)->withTrashed();
    }
}
