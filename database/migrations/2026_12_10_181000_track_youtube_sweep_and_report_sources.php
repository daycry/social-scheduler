<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('youtube_retention_status', fn (Blueprint $t) => $t->timestamp('first_sweep_at')->nullable());
        Schema::table('reports', function (Blueprint $t) {
            $t->string('competitor_network')->nullable();
            $t->json('highlight_target_uuids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reports', fn (Blueprint $t) => $t->dropColumn(['competitor_network', 'highlight_target_uuids']));
        Schema::table('youtube_retention_status', fn (Blueprint $t) => $t->dropColumn('first_sweep_at'));
    }
};
