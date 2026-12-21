<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Las miniaturas de PNG y WebP con transparencia se generaban sobre negro. `media:thumbnails` (cada diez minutos) las rehace.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('media_assets')->whereIn('mime', ['image/png', 'image/webp'])->whereNotNull('thumbnail_etag')
            ->update(['thumbnail_etag' => null, 'thumbnail_failed_at' => null]);
    }

    public function down(): void
    {
        // Las miniaturas son derivados regenerables: no hay nada que restaurar.
    }
};
