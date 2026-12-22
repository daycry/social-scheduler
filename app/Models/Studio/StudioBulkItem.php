<?php

namespace App\Models\Studio;

use App\Models\Concerns\HasPublicUuid;
use App\Models\Post;
use App\Scopes\UserScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una fila del lote. `values` sigue el orden de `columns` del lote. */
class StudioBulkItem extends Model
{
    use HasPublicUuid;

    public const STATUSES = ['pending', 'exporting', 'ready', 'failed', 'cancelled'];

    protected $guarded = ['id'];

    protected $hidden = ['run_id'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'values' => 'array', 'scheduled_at' => 'immutable_datetime'];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(StudioBulkRun::class, 'run_id')->withoutGlobalScope(UserScope::class);
    }

    public function design(): BelongsTo
    {
        return $this->belongsTo(Design::class)->withoutGlobalScope(UserScope::class);
    }

    public function export(): BelongsTo
    {
        return $this->belongsTo(DesignExport::class)->withoutGlobalScope(UserScope::class);
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class)->withoutGlobalScope(UserScope::class);
    }
}
