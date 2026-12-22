<?php

namespace App\Models;

use App\Connectors\Network;
use App\Models\Concerns\BelongsToUser;
use App\Models\Concerns\PrunesByAge;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/** Metricas de una publicacion (destino) en un dia; `null` = no disponible. */
class PostMetricSnapshot extends Model
{
    use BelongsToUser;
    use PrunesByAge;

    protected static function retentionKey(): string
    {
        return 'metric_snapshots_days';
    }

    protected static function pruneColumn(): string
    {
        return 'date';
    }

    protected static function pruneScope(Builder $query): Builder
    {
        // La ultima de cada publicacion se conserva siempre: es su total. La subconsulta va derivada porque MySQL no deja leer la tabla que borra.
        $latest = static::withoutGlobalScopes()->selectRaw('max(id) as id')->groupBy('post_target_id');

        return $query->whereNotIn('id', DB::query()->fromSub($latest, 'latest')->select('id'));
    }

    protected $fillable = ['user_id', 'post_target_id', 'social_account_id', 'network', 'date', 'metrics', 'collected_at'];

    protected function casts(): array
    {
        return [
            'network' => Network::class,
            'metrics' => 'array',
            'collected_at' => 'datetime',
        ];
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(PostTarget::class, 'post_target_id');
    }
}
