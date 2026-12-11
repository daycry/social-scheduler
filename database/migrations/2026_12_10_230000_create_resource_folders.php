<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resource_folders', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('resource_folders')->cascadeOnDelete();
            $table->string('name', 150);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['brand_id', 'parent_id']);
        });
        Schema::table('studio_assets', function (Blueprint $table) {
            $table->boolean('resource_backfilled')->default(false);
            $table->foreignId('folder_id')->nullable()->constrained('resource_folders')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('studio_assets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('folder_id');
            $table->dropColumn('resource_backfilled');
        });
        Schema::dropIfExists('resource_folders');
    }
};
