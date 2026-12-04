<?php

namespace App\Models\Studio;

use App\Models\Brand;
use App\Models\Concerns\BelongsToUser;
use App\Models\Concerns\HasPublicUuid;
use App\Scopes\UserScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class StudioFont extends Model
{
    use BelongsToUser;
    use HasPublicUuid;

    protected $table = 'studio_fonts';

    protected $guarded = ['id'];

    protected $hidden = ['user_id', 'disk', 'path', 'source_sha256'];

    protected static function booted(): void
    {
        static::saved(function (self $font): void {
            if ($font->wasRecentlyCreated || $font->wasChanged(['family', 'weight', 'style', 'status', 'archived_at', 'sha256'])) {
                $font->advanceCatalogVersion();
            }
        });
        static::deleted(fn (self $font) => $font->advanceCatalogVersion());
    }

    private function advanceCatalogVersion(): void
    {
        DB::table('brands')->where('id', $this->brand_id)->where('user_id', $this->user_id)->increment('studio_font_catalog_version');
    }

    protected function casts(): array
    {
        return ['weight' => 'integer', 'size' => 'integer', 'archived_at' => 'datetime'];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class)->withoutGlobalScope(UserScope::class);
    }
}
