<?php

namespace App\Models;

use App\Enums\PostStatus;
use App\Models\Concerns\BelongsToUser;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Studio\DesignExport;
use App\Scopes\UserScope;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use InvalidArgumentException;

/**
 * Publicacion (texto + media + fecha) que se envia a una o varias cuentas mediante sus `PostTarget`.
 * `scheduled_at` va siempre en UTC; la zona horaria es la de la marca. `status` es el agregado de los
 * targets (los estados reales viven en cada target).
 *
 * Las relaciones internas quitan el UserScope: se llega a ellas desde un padre ya acotado al usuario
 * (o desde un job que opta explicitamente por withoutUserScope), y sin usuario autenticado el scope
 * las dejaria vacias.
 *
 * Borrar es un soft delete (papelera, PA-06): `TrashService` restaura y `posts:purge-trash` elimina pasados 30 dias.
 */
class Post extends Model
{
    use BelongsToUser, HasFactory, SoftDeletes;
    use HasPublicUuid;

    protected $fillable = ['text', 'notes', 'scheduled_at', 'status'];

    /** Aprobacion (T-19): `approval_status` nulo = el post no requiere aprobacion. */
    public const APPROVAL_PENDING = 'pendiente';

    public const APPROVAL_APPROVED = 'aprobado';

    public const APPROVAL_REJECTED = 'rechazado';

    /** ¿Puede publicarse? Sin aprobacion requerida o aprobado. */
    public function isPublishable(): bool
    {
        return $this->approval_status === null || $this->approval_status === self::APPROVAL_APPROVED;
    }

    /** Regla de C-03 (CA-12): un post solo admite una campaña de su propia marca. */
    protected static function booted(): void
    {
        static::saving(function (Post $post): void {
            if ($post->campaign_id === null || ! $post->isDirty('campaign_id')) {
                return;
            }

            $campaignBrand = Campaign::withoutUserScope()->whereKey($post->campaign_id)->value('brand_id');

            if ($campaignBrand === null || (int) $campaignBrand !== (int) $post->brand_id) {
                throw new InvalidArgumentException('La campaña debe ser de la misma marca que el post.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'status' => PostStatus::class,
            'approval_requested_at' => 'datetime',
            'approval_decided_at' => 'datetime',
            'series_exception' => 'boolean',
            'recycle_family_id' => 'integer',
            'recycle_dismissed_at' => 'datetime',
        ];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class)->withoutGlobalScope(UserScope::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class)->withoutGlobalScope(UserScope::class);
    }

    public function series(): BelongsTo
    {
        return $this->belongsTo(PostSeries::class, 'series_id')->withoutGlobalScope(UserScope::class);
    }

    public function targets(): HasMany
    {
        return $this->hasMany(PostTarget::class)->withoutGlobalScope(UserScope::class);
    }

    public function designExport(): BelongsTo
    {
        return $this->belongsTo(DesignExport::class);
    }

    public function media(): BelongsToMany
    {
        return $this->belongsToMany(MediaAsset::class, 'post_media')
            ->withoutGlobalScope(UserScope::class)->withPivot('position')->orderByPivot('position');
    }

    /** Identificadores de todos los archivos adjuntos, incluidas las portadas por destino. */
    public function attachedMediaIds(): array
    {
        $this->loadMissing(['media', 'targets.mediaItems']);
        $targetIds = $this->targets->flatMap(fn (PostTarget $target) => collect($target->media)
            ->flatMap(fn (array $item) => [$item['id'], $item['cover_id']]));

        return $this->media->pluck('id')->merge($targetIds)->filter()->unique()->sort()->values()->all();
    }

    /** Fecha programada en la zona horaria de la marca. */
    public function scheduledAtLocal(): ?CarbonInterface
    {
        return $this->scheduled_at?->copy()->setTimezone($this->brand->timezone ?: 'UTC');
    }

    /** Recalcula el estado agregado a partir de los targets. */
    public function syncStatus(): static
    {
        $statuses = $this->targets()->pluck('status')->map(fn ($s) => $s instanceof PostStatus ? $s : PostStatus::from($s));

        $this->status = match (true) {
            $statuses->isEmpty() => PostStatus::Draft,
            $statuses->contains(fn (PostStatus $s) => $s->isInFlight()) => PostStatus::Publishing,
            $statuses->contains(PostStatus::Scheduled) => PostStatus::Scheduled,
            $statuses->contains(PostStatus::Draft) => PostStatus::Draft,
            $statuses->contains(PostStatus::Failed) => PostStatus::Failed,
            default => PostStatus::Published,
        };
        $this->save();

        return $this;
    }
}
