<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // El esquema original solo contiene Instagram. La migración histórica de las 16:00 filtra por red.
    public function up(): void
    {
        if (! Schema::hasColumn('competitors', 'network')) {
            Schema::table('competitors', fn (Blueprint $t) => $t->string('network', 20)->default('instagram'));
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('competitors', 'external_id') && Schema::hasColumn('competitors', 'network')) {
            Schema::table('competitors', fn (Blueprint $t) => $t->dropColumn('network'));
        }
    }
};
