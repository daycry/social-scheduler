<?php

namespace App\Models;

use App\Enums\Audience;
use App\Enums\PostStatus;
use App\Models\Concerns\BelongsToUser;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Studio\DesignExport;
use App\Scopes\UserScope;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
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

    /**
     * Estado agregado: el primer grupo del que haya algún destino manda sobre los siguientes.
     *
     * @return list<array{0: PostStatus, 1: list<PostStatus>}>
     */
    private static function precedence(): array
    {
        return [
            [PostStatus::Publishing, [PostStatus::Publishing, PostStatus::Processing]],
            [PostStatus::Scheduled, [PostStatus::Scheduled]],
            [PostStatus::Draft, [PostStatus::Draft]],
            [PostStatus::Failed, [PostStatus::Failed]],
            [PostStatus::Published, [PostStatus::Published]],
        ];
    }

    /** @param  Collection<int, PostStatus>  $statuses */
    private static function aggregate(Collection $statuses): PostStatus
    {
        foreach (self::precedence() as [$status, $members]) {
            if ($statuses->contains(fn (PostStatus $s) => in_array($s, $members, true))) {
                return $status;
            }
        }

        return PostStatus::Draft;
    }

    /** Recalcula el estado agregado a partir de los targets. */
    public function syncStatus(): static
    {
        $this->status = self::aggregate($this->targets()->pluck('status')->map(fn ($s) => $s instanceof PostStatus ? $s : PostStatus::from($s)));
        $this->save();

        return $this;
    }

    /** @return Collection<int, PostTarget> Destinos que ve esa audiencia. */
    public function targetsFor(Audience $audience): Collection
    {
        return $this->targets->filter(fn (PostTarget $t) => $audience->sees($t->network))->values();
    }

    /** Estado para esa audiencia: si hay destinos que no ve, el de los demás, para no contar lo que respondió esa red. */
    public function statusFor(Audience $audience): PostStatus
    {
        return $this->hiddenNetworksFor($audience) === [] ? $this->status : self::aggregate($this->targetsFor($audience)->pluck('status'));
    }

    /** @return list<string> Redes de sus destinos que esa audiencia no ve. */
    public function hiddenNetworksFor(Audience $audience): array
    {
        // La web lo ve todo: no hace falta cargar los destinos para saberlo.
        return $audience === Audience::Web ? [] : $audience->hiddenAmong($this->targets->pluck('network'));
    }

    /** Deja fuera las publicaciones cuyos destinos no ve ninguno esa audiencia; las que no tienen destinos se conservan. */
    public function scopeVisibleTo(Builder $query, Audience $audience): Builder
    {
        $hidden = $audience->hiddenNetworks();

        return $hidden === [] ? $query : $query->where(fn (Builder $q) => $q
            ->whereDoesntHave('targets', fn (Builder $t) => $t->withoutGlobalScope(UserScope::class)->whereIn('network', $hidden))
            ->orWhereHas('targets', fn (Builder $t) => $t->withoutGlobalScope(UserScope::class)->whereNotIn('network', $hidden)));
    }

    /** Las que están en ese estado para esa audiencia (el mismo cálculo que `statusFor()`). */
    public function scopeWithStatusFor(Builder $query, PostStatus $status, Audience $audience): Builder
    {
        $hidden = $audience->hiddenNetworks();
        if ($hidden === []) {
            return $query->where('status', $status);
        }
        $visible = fn (array $statuses) => fn (Builder $t) => $t->withoutGlobalScope(UserScope::class)->whereNotIn('network', $hidden)->whereIn('status', $statuses);
        $mixed = fn (Builder $t) => $t->withoutGlobalScope(UserScope::class)->whereIn('network', $hidden);
        $before = [];
        $members = null;
        foreach (self::precedence() as [$aggregate, $group]) {
            if ($aggregate === $status) {
                $members = $group;
                break;
            }
            array_push($before, ...$group);
        }

        return $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $own) => $own->where('status', $status)->whereDoesntHave('targets', $mixed))
            ->when($members !== null, fn (Builder $q) => $q->orWhere(fn (Builder $derived) => $derived
                ->whereHas('targets', $mixed)->whereHas('targets', $visible($members))->whereDoesntHave('targets', $visible($before)))));
    }
}
