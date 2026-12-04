<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLES = [
        'brand_id' => 'brands',
        'post_id' => 'posts',
        'post_target_id' => 'post_targets',
        'target_id' => 'post_targets',
        'comment_id' => 'inbox_comments',
        'account_id' => 'social_accounts',
        'social_account_id' => 'social_accounts',
        'user_id' => 'users',
        'design_id' => 'studio_designs',
        'export_id' => 'studio_design_exports',
        'goal_id' => 'goals',
        'series_id' => 'post_series',
        'site_id' => 'sites',
        'smart_link_id' => 'smart_links',
        'block_id' => 'smart_link_blocks',
        'media_id' => 'media_assets',
        'media_ids' => 'media_assets',
        'report_id' => 'reports',
        'schedule_id' => 'report_schedules',
    ];

    private const PATHS = [
        'brands' => 'brands',
        'posts' => 'posts',
        'studio/designs' => 'studio_designs',
        'sites' => 'sites',
        'reports' => 'reports',
        'report-schedules' => 'report_schedules',
        'digest' => 'users',
        'media' => 'media_assets',
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            $this->rewrite(DB::table('notifications'), 'data');

            // A delivery queued before the cutover also uses the public contract on its next attempt.
            $pending = DB::table('webhook_events')->whereExists(fn ($q) => $q
                ->selectRaw('1')->from('webhook_deliveries')
                ->whereColumn('webhook_deliveries.webhook_event_id', 'webhook_events.id')
                ->where('webhook_deliveries.status', 'pending'));
            $this->rewrite($pending, 'body');
        });
    }

    private function rewrite(Builder $query, string $column): void
    {
        (clone $query)->select('id')->chunkById(500, function ($rows) use ($query, $column): void {
            DB::transaction(function () use ($query, $column, $rows): void {
                $lookup = $this->lookup();
                $current = (clone $query)->whereIn('id', $rows->pluck('id'))->orderBy('id')->lockForUpdate()->get(['id', $column]);
                foreach ($current as $row) {
                    $data = json_decode($row->{$column}, true, flags: JSON_THROW_ON_ERROR);
                    $converted = $this->convert($data, $lookup);
                    if ($converted !== $data) {
                        DB::table($query->from)->where('id', $row->id)
                            ->update([$column => json_encode($converted, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                    }
                }
            }, 3);
        });
    }

    private function lookup(): Closure
    {
        $cache = [];

        return static function (string $table, mixed $id) use (&$cache): mixed {
            if (! is_int($id) && (! is_string($id) || ! ctype_digit($id))) {
                return $id;
            }
            if (! array_key_exists($id, $cache[$table] ?? [])) {
                $cache[$table][$id] = DB::table($table)->where('id', $id)->value('uuid');
            }

            return $cache[$table][$id];
        };
    }

    private function convert(array $data, Closure $lookup): array
    {
        if (($data['type'] ?? null) === 'media_missing' && is_numeric($data['post_id'] ?? null)) {
            $data['message'] = 'Falta un archivo de la publicación. Edítala y vuelve a elegir la media.';
        }
        foreach ($data as $field => $value) {
            if (isset(self::TABLES[$field])) {
                $table = self::TABLES[$field];
                $data[$field] = is_array($value)
                    ? array_values(array_filter(array_map(fn ($id) => $lookup($table, $id), $value)))
                    : $lookup($table, $value);
            } elseif (is_array($value)) {
                $data[$field] = $this->convert($value, $lookup);
            } elseif (in_array($field, ['url', 'action_url'], true) && is_string($value)) {
                $data[$field] = $this->url($value, $lookup);
            }
        }

        return $data;
    }

    private function url(string $url, Closure $lookup): ?string
    {
        // Historical notifications store relative routes. A deleted resource no longer has a link.
        if (! str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return $url;
        }
        $missing = false;
        foreach (self::PATHS as $prefix => $table) {
            $url = preg_replace_callback('~^/'.$prefix.'/(\d+)(?=/|\?|$)~', function (array $match) use ($lookup, $prefix, $table, &$missing): string {
                $uuid = $lookup($table, $match[1]);
                $missing = $uuid === null;

                return '/'.$prefix.'/'.$uuid;
            }, $url);
            if ($missing) {
                return null;
            }
        }

        return preg_replace_callback('/([?&])([a-z_]+_id)=(\d+)(?=&|#|$)/', static function (array $match) use ($lookup): string {
            $table = self::TABLES[$match[2]] ?? null;

            return $table === null ? $match[0] : $match[1].$match[2].'='.$lookup($table, $match[3]);
        }, $url);
    }

    public function down(): void
    {
        // This is a one-way data conversion. Deleted records cannot recover their former keys.
    }
};
