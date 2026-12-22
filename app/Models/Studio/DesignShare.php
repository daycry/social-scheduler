<?php

namespace App\Models\Studio;

use App\Models\Concerns\HasPublicUuid;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Acceso de un usuario registrado a un diseño ajeno. Sin UserScope: lo consulta tanto el propietario como el invitado. */
class DesignShare extends Model
{
    use HasPublicUuid;

    protected $table = 'studio_design_shares';

    protected $guarded = ['id'];

    /** Accesos en vigor de una persona: ninguno mientras no haya verificado su correo. */
    public function scopeInForceFor(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId)->whereHas('guest', fn (Builder $guest) => $guest->whereNotNull('email_verified_at'));
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
