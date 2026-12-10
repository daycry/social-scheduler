<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // El día 20 crea network y external_id juntas. Un esquema multirred ya instalado conserva ambas.
    public function up(): void
    {
        if (! Schema::hasColumn('competitors', 'external_id') && Schema::hasColumn('competitors', 'network')) {
            Schema::table('competitors', fn (Blueprint $t) => $t->dropColumn('network'));
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('competitors', 'network')) {
            Schema::table('competitors', fn (Blueprint $t) => $t->string('network', 20)->default('instagram'));
        }
    }
};
