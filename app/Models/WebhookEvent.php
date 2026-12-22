<?php

namespace App\Models;

use App\Connectors\Network;
use App\Enums\Audience;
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

    /** ¿Puede salir de la aplicación? Los eventos guardados de una red que solo se gestiona desde la web no se envían. */
    public function isDeliverable(): bool
    {
        $network = Network::tryFrom((string) (json_decode($this->body, true, flags: JSON_THROW_ON_ERROR)['data']['network'] ?? ''));

        return $network === null || Audience::External->sees($network);
    }

    protected function casts(): array
    {
        return ['brand_id' => 'integer'];
    }
}
