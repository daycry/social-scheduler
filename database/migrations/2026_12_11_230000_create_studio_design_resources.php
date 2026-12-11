<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_design_resources', function (Blueprint $table) {
            $table->foreignId('design_id')->constrained('studio_designs')->cascadeOnDelete();
            $table->foreignId('media_asset_id')->constrained('media_assets')->cascadeOnDelete();
            $table->primary(['design_id', 'media_asset_id']);
            $table->index(['media_asset_id', 'design_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_design_resources');
    }
};
