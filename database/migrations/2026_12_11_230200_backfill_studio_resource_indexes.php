<?php

use App\Services\Media\StudioResourceBackfill;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(StudioResourceBackfill::class)->run();
    }

    public function down(): void
    {
        // Los enlaces derivados también incluyen escrituras posteriores al backfill.
    }
};
