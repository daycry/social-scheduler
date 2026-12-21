<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Cupos diarios (`App\Support\DailyQuota`): vivían en la caché y vaciarla devolvía lo ya gastado. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_quotas', function (Blueprint $table) {
            $table->string('name', 80);
            $table->date('day')->index();
            $table->unsignedInteger('used')->default(0);
            $table->primary(['name', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_quotas');
    }
};
