<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Motivo por el que la autolista esta parada (N-BE-08), como en las series: se muestra en su pagina y se avisa solo cuando cambia.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('autolists', function (Blueprint $table) {
            $table->string('last_error', 1000)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('autolists', function (Blueprint $table) {
            $table->dropColumn('last_error');
        });
    }
};
