<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_design_exports', function (Blueprint $table) {
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('file_expired_at')->nullable();
        });
        DB::table('studio_design_exports')->where('status', 'ready')->update(['ready_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('studio_design_exports', function (Blueprint $table) {
            $table->dropColumn(['ready_at', 'file_expired_at']);
        });
    }
};
