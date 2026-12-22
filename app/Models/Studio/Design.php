<?php

namespace App\Models\Studio;

use App\Models\Brand;
use App\Models\BrandCollaborator;
use App\Models\Concerns\BelongsToUser;
use App\Models\Concerns\HasPublicUuid;
use App\Scopes\UserScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

class Design extends Model
{
    use BelongsToUser, SoftDeletes;
    use HasPublicUuid;

    protected $table = 'studio_designs';

    /** Todas las columnas salvo `document`, que puede ocupar megas y no hace falta para comprobar permisos o revisiones. */
    private const COLUMNS_WITHOUT_DOCUMENT = [
        'id', 'uuid', 'user_id', 'brand_id', 'folder_id', 'name', 'width', 'height', 'page_count', 'revision', 'is_template', 'kit_reference',
        'approval_status', 'approval_revision', 'approval_signature', 'approval_comment', 'approval_requested_at', 'approval_decided_at', 'approval_decided_by',
        'copied_from_id', 'copied_by_id', 'thumbnail_path', 'thumbnail_revision', 'thumbnail_font_catalog_version',
        'created_at', 'updated_at', 'deleted_at',
    ];

    protected $guarded = ['id'];

    protected $hidden = [
        'approval_status', 'approval_revision', 'approval_signature', 'approval_comment',
        'approval_requested_at', 'approval_decided_at', 'approval_decided_by', 'copied_from_id', 'copied_by_id',
    ];

    protected function casts(): array
    {
        return ['document' => 'array', 'kit_reference' => 'array', 'revision' => 'integer', 'approval_revision' => 'integer', 'approval_requested_at' => 'datetime', 'approval_decided_at' => 'datetime', 'is_template' => 'boolean', 'width' => 'integer', 'height' => 'integer', 'page_count' => 'integer'];
    }

    public function approvalIsCurrent(): bool
    {
        return $this->approval_revision === $this->revision;
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class)->withoutGlobalScope(UserScope::class);
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(DesignFolder::class)->withoutGlobalScope(UserScope::class);
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(DesignRevision::class)->withoutGlobalScope(UserScope::class);
    }

    public function exports(): HasMany
    {
        return $this->hasMany(DesignExport::class)->withoutGlobalScope(UserScope::class);
    }

    /** @return Builder<BrandCollaborator> */
    public static function brandApproverGrant(int $userId): Builder
    {
        return BrandCollaborator::query()->approverFor($userId)
            ->whereColumn('brand_collaborators.brand_id', 'studio_designs.brand_id')
            ->whereColumn('brand_collaborators.owner_id', 'studio_designs.user_id');
    }

    public function scopeWithoutDocument(Builder $query): Builder
    {
        return $query->select($this->qualifyColumns(self::COLUMNS_WITHOUT_DOCUMENT));
    }

    /** Los diseños propios, los compartidos directamente y los de marcas que el usuario aprueba. */
    public function scopeVisibleTo(Builder $query, int $userId): Builder
    {
        return $query->withoutGlobalScope(UserScope::class)
            ->where(fn (Builder $scope) => $scope->where($this->qualifyColumn('user_id'), $userId)
                ->orWhereIn($this->qualifyColumn('id'), DesignShare::query()->inForceFor($userId)->select('design_id'))
                ->orWhereExists(self::brandApproverGrant($userId)->selectRaw('1')));
    }

    /**
     * El binding responde 404 a quien no puede ver el diseño. Las operaciones solo del propietario lo vuelven a comprobar en el
     * servicio (`owned`).
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        return parent::resolveRouteBindingQuery($query, $value, $field)->visibleTo((int) Auth::id());
    }
}
