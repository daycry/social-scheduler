<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('studio_revision_resources')) {
            Schema::create('studio_revision_resources', function (Blueprint $table) {
                $table->foreignId('revision_id')->constrained('studio_design_revisions')->cascadeOnDelete();
                $table->foreignId('media_asset_id')->constrained('media_assets')->restrictOnDelete();
                $table->primary(['revision_id', 'media_asset_id']);
                $table->index(['media_asset_id', 'revision_id']);
            });
        }
        if (! Schema::hasTable('studio_export_resources')) {
            Schema::create('studio_export_resources', function (Blueprint $table) {
                $table->foreignId('export_id')->constrained('studio_design_exports')->cascadeOnDelete();
                $table->foreignId('media_asset_id')->constrained('media_assets')->cascadeOnDelete();
                $table->primary(['export_id', 'media_asset_id']);
                $table->index(['media_asset_id', 'export_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_export_resources');
        Schema::dropIfExists('studio_revision_resources');
    }
};
