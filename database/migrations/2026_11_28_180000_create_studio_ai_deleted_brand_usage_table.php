<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_ai_deleted_brand_usage', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 20);
            $table->date('usage_day');
            $table->unsignedInteger('units');
            $table->primary(['user_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_ai_deleted_brand_usage');
    }
};
