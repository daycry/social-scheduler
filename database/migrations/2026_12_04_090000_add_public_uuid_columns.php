<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const TABLES = [
        'brands', 'users', 'posts', 'post_targets', 'social_accounts', 'media_assets',
        'studio_designs', 'studio_design_exports', 'studio_design_folders', 'studio_design_comments',
        'studio_design_shares', 'studio_design_links', 'studio_design_revisions', 'studio_fonts',
        'studio_datasets', 'studio_image_jobs', 'full_exports', 'reports', 'report_schedules',
        'report_templates', 'inbox_comments', 'inbox_comment_notes', 'inbox_saved_replies',
        'post_series', 'brand_collaborators', 'sites', 'site_tokens', 'site_messages',
        'smart_links', 'smart_link_blocks', 'smart_link_subscribers', 'short_links', 'campaigns',
        'saved_texts', 'autolists', 'autolist_items', 'post_templates', 'calendar_views', 'goals',
        'webhooks', 'push_subscriptions', 'competitors', 'personal_access_tokens', 'passkeys',
    ];

    // On a fresh install their later create migrations define the UUID column.
    private const LATE_TABLES = ['studio_ai_jobs', 'canva_jobs'];

    public function up(): void
    {
        foreach ($this->tables() as $tableName) {
            $columns = array_column(Schema::getColumns($tableName), null, 'name');
            if (! isset($columns['uuid'])) {
                Schema::table($tableName, fn (Blueprint $table) => $table->char('uuid', 36)->nullable());
            }

            $nullable = $columns['uuid']['nullable'] ?? true;
            if ($nullable) {
                $this->backfill($tableName, isset($columns['created_at']));
            }

            if (! Schema::hasIndex($tableName, ['uuid'], 'unique')) {
                Schema::table($tableName, fn (Blueprint $table) => $table->unique('uuid'));
            }

            if ($nullable) {
                Schema::table($tableName, fn (Blueprint $table) => $table->char('uuid', 36)->nullable(false)->change());
            }
        }
    }

    public function down(): void
    {
        foreach ($this->tables() as $tableName) {
            if (! Schema::hasColumn($tableName, 'uuid')) {
                continue;
            }

            foreach (Schema::getIndexes($tableName) as $index) {
                if ($index['columns'] === ['uuid'] && $index['unique']) {
                    Schema::table($tableName, fn (Blueprint $table) => $table->dropUnique($index['name']));
                }
            }

            Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn('uuid'));
        }
    }

    private function tables(): array
    {
        return array_merge(self::TABLES, array_filter(self::LATE_TABLES, fn (string $table) => Schema::hasTable($table)));
    }

    private function backfill(string $table, bool $hasCreatedAt): void
    {
        $pending = DB::table($table)->whereNull('uuid');
        $pending->select($hasCreatedAt ? ['id', 'created_at'] : ['id'])
            ->chunkById(500, function ($rows) use ($pending) {
                DB::transaction(function () use ($rows, $pending) {
                    foreach ($rows as $row) {
                        $createdAt = isset($row->created_at) ? CarbonImmutable::parse($row->created_at, 'UTC') : null;
                        (clone $pending)->where('id', $row->id)->update(['uuid' => (string) Str::uuid7($createdAt)]);
                    }
                });
            });
    }
};
