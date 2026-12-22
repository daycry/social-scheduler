<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Aditiva (N-SG-03): de qué diseño salió una copia y qué invitado la creó (nulo si fue el propietario). Retirar el acceso al original
// alcanza así a las copias de esa persona.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_designs', function (Blueprint $table) {
            $table->foreignId('copied_from_id')->nullable()->constrained('studio_designs')->nullOnDelete();
            $table->foreignId('copied_by_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('studio_designs', function (Blueprint $table) {
            $table->dropForeign(['copied_from_id']);
            $table->dropForeign(['copied_by_id']);
            $table->dropColumn(['copied_from_id', 'copied_by_id']);
        });
    }
};
