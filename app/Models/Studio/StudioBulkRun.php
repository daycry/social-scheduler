<?php

namespace App\Models\Studio;

use App\Models\Concerns\BelongsToUser;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\PrunesByAge;
use App\Scopes\UserScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Un lote de diseños: el documento de partida congelado, las columnas de la tabla y qué hueco rellena cada una. */
class StudioBulkRun extends Model
{
    use BelongsToUser;
    use HasPublicUuid;
    use PrunesByAge;

    public const ACTIVE = ['pending', 'processing'];

    protected $guarded = ['id'];

    protected $hidden = ['document', 'kit_reference', 'request_key', 'request_hash'];

    protected static function retentionKey(): string
    {
        return 'studio_bulk_runs_days';
    }

    protected static function pruneScope(Builder $query): Builder
    {
        return $query->whereNotIn('status', self::ACTIVE);
    }

    protected function casts(): array
    {
        return ['design_revision' => 'integer', 'document' => 'array', 'kit_reference' => 'array', 'columns' => 'array', 'mapping' => 'array',
            'publication' => 'array', 'export' => 'array', 'finished_at' => 'datetime'];
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    public function design(): BelongsTo
    {
        return $this->belongsTo(Design::class)->withoutGlobalScope(UserScope::class);
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(DesignFolder::class)->withoutGlobalScope(UserScope::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(StudioBulkItem::class, 'run_id')->orderBy('position');
    }
}
