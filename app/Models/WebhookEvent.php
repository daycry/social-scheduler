<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Concerns\PrunesByAge;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class WebhookEvent extends Model
{
    use BelongsToUser;
    use PrunesByAge;

    protected static function retentionKey(): string
    {
        return 'webhooks_days';
    }

    /** Solo eventos sin entregas: borrar uno arrastraria las que siguen pendientes. */
    protected static function pruneScope(Builder $query): Builder
    {
        return $query->whereNotIn('id', WebhookDelivery::withoutUserScope()->select('webhook_event_id'));
    }

    public $incrementing = false;

    protected $keyType = 'string';

    protected $hidden = ['body'];

    protected function casts(): array
    {
        return ['brand_id' => 'integer'];
    }
}
