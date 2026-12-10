<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['reports', 'full_exports'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->json('source_account_ids')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['reports', 'full_exports'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('source_account_ids'));
        }
    }
};
