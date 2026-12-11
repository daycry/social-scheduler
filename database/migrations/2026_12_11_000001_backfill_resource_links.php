<?php

use App\Services\Media\ResourceBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        app(ResourceBackfill::class)->run();
    }

    public function down(): void
    {
        DB::table('studio_assets')->where('resource_backfilled', true)->whereNull('folder_id')->delete();
    }
};
