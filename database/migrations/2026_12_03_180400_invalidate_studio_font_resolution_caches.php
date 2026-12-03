<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

return new class extends Migration
{
    public function up(): void
    {
        $this->invalidateCaches();
    }

    public function down(): void
    {
        $this->invalidateCaches();
    }

    private function invalidateCaches(): void
    {
        $families = array_column(File::json(resource_path('js/Studio/font-library.json'), flags: JSON_THROW_ON_ERROR), 'family');

        // Thumbnails and previews from before the precedence change can still contain the wrong weight.
        DB::table('brands')->whereIn('id', DB::table('studio_fonts')->select('brand_id')
            ->whereIn('family', $families)->where('status', 'ready')->whereNull('archived_at'))
            ->increment('studio_font_catalog_version');
    }
};
