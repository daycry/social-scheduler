<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_design_exports', function (Blueprint $table) {
            $table->timestamp('file_expired_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('studio_design_exports', function (Blueprint $table) {
            $table->dropColumn('file_expired_at');
        });
    }
};
