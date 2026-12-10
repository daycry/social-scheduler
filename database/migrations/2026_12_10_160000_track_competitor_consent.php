<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_accounts', fn (Blueprint $table) => $table->unsignedInteger('consent_generation')->default(0));
        // No se registraba qué autorización se usó al recurrir a otra cuenta de la marca.
        DB::table('competitors')->where('network', 'youtube')->delete();
    }

    public function down(): void
    {
        Schema::table('social_accounts', fn (Blueprint $table) => $table->dropColumn('consent_generation'));
    }
};
