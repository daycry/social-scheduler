<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Para quién se genera el informe: `web` (todas las redes) o `external` (MCP y API, sin las redes que solo se gestionan desde la web). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reports', fn (Blueprint $t) => $t->string('audience', 16)->default('web'));
    }

    public function down(): void
    {
        Schema::table('reports', fn (Blueprint $t) => $t->dropColumn('audience'));
    }
};
