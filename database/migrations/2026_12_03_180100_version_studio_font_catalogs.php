<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brands', fn (Blueprint $table) => $table->unsignedBigInteger('studio_font_catalog_version')->default(0));
        Schema::table('studio_designs', fn (Blueprint $table) => $table->unsignedBigInteger('thumbnail_font_catalog_version')->default(0));
    }

    public function down(): void
    {
        Schema::table('studio_designs', fn (Blueprint $table) => $table->dropColumn('thumbnail_font_catalog_version'));
        Schema::table('brands', fn (Blueprint $table) => $table->dropColumn('studio_font_catalog_version'));
    }
};
