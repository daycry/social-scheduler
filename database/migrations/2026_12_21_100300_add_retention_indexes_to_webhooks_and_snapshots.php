<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Tablas que se suman a `model:prune` (BE-09) y la columna por la que se filtran: sin índice la poda recorre la tabla entera. */
    private const INDEXES = [
        'webhook_events' => 'created_at',
        'webhook_deliveries' => 'created_at',
        'account_snapshots' => 'date',
        'post_metric_snapshots' => 'date',
        'competitor_snapshots' => 'date',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $column) {
            Schema::table($table, fn (Blueprint $t) => $t->index($column, "{$table}_{$column}_prune"));
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $column) {
            Schema::table($table, fn (Blueprint $t) => $t->dropIndex("{$table}_{$column}_prune"));
        }
    }
};
