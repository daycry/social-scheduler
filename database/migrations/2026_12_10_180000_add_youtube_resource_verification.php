<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX_PREFIX = [
        'social_accounts' => null, 'post_targets' => 'social_account_id', 'inbox_comments' => 'social_account_id',
        // El índice de la FK ya cubre los pocos competidores por cuenta. MySQL debe conservarlo al revertir.
        'competitors' => null,
    ];

    public function up(): void
    {
        foreach (self::INDEX_PREFIX as $table => $prefix) {
            Schema::table($table, function (Blueprint $t) use ($prefix) {
                $t->timestamp('youtube_verified_at')->nullable();
                if ($prefix !== null) {
                    $t->index([$prefix, 'youtube_verified_at']);
                }
            });
        }
        // Dos UPDATE portables implementan max(origen, suelo), incluso con origen desconocido.
        $installed = now('UTC');
        $floor = $installed->copy()->subDays(25)->startOfDay();
        foreach (['social_accounts' => 'created_at', 'post_targets' => 'COALESCE(published_at, created_at)', 'inbox_comments' => 'created_at', 'competitors' => 'created_at'] as $table => $origin) {
            // En una instalación desde cero la migración multirred de competidores se ejecuta después.
            if ($table === 'competitors' && ! Schema::hasColumn($table, 'network')) {
                continue;
            }
            $rows = DB::table($table)->where('network', 'youtube');
            (clone $rows)->update(['youtube_verified_at' => DB::raw($origin)]);
            $rows->where(fn ($q) => $q->whereNull('youtube_verified_at')->orWhere('youtube_verified_at', '<', $floor))
                ->update(['youtube_verified_at' => $floor]);
        }
        Schema::create('youtube_retention_status', function (Blueprint $t) {
            $t->unsignedTinyInteger('id')->primary();
            $t->timestamp('installed_at');
            $t->timestamp('completed_at')->nullable();
        });
        DB::table('youtube_retention_status')->insert(['id' => 1, 'installed_at' => $installed]);
    }

    public function down(): void
    {
        Schema::dropIfExists('youtube_retention_status');
        foreach (self::INDEX_PREFIX as $table => $prefix) {
            Schema::table($table, function (Blueprint $t) use ($prefix) {
                if ($prefix !== null) {
                    $t->dropIndex([$prefix, 'youtube_verified_at']);
                }
                $t->dropColumn('youtube_verified_at');
            });
        }
    }
};
