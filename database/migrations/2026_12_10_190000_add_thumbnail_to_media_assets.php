<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_assets', function (Blueprint $table) {
            $table->char('thumbnail_etag', 64)->nullable();
            $table->timestamp('thumbnail_failed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('media_assets', fn (Blueprint $table) => $table->dropColumn(['thumbnail_etag', 'thumbnail_failed_at']));
    }
};
