<?php

namespace App\Services\Media;

use App\Services\Studio\StudioCollab;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

final class ResourceBackfill
{
    public function run(): void
    {
        $hasTargetMedia = Schema::hasTable('post_target_media');
        DB::table('posts')->chunkById(200, function ($posts) use ($hasTargetMedia) {
            $common = DB::table('post_media')->whereIn('post_id', $posts->pluck('id'))->get()->groupBy('post_id');
            $targets = DB::table('post_targets')->whereIn('post_id', $posts->pluck('id'))->get()->groupBy('post_id');
            $overrides = $hasTargetMedia
                ? DB::table('post_target_media')->whereIn('post_target_id', $targets->flatten(1)->pluck('id'))->get()->groupBy('post_target_id')
                : collect();
            $rows = [];
            foreach ($posts as $post) {
                $ids = $common->get($post->id, collect())->pluck('media_asset_id');
                foreach ($targets->get($post->id, []) as $target) {
                    if ($target->user_id !== $post->user_id) {
                        continue;
                    }
                    foreach ($overrides->get($target->id, []) as $item) {
                        $ids->push($item->media_asset_id, $item->cover_id);
                    }
                    foreach ($this->decode($target->media ?? '[]', 'post_targets', $target->id) as $item) {
                        if (is_array($item)) {
                            $ids->push($item['id'] ?? null, $item['cover_id'] ?? null);
                        }
                    }
                }
                $rows[] = [$post, $ids->filter(fn ($id) => is_int($id) || (is_string($id) && ctype_digit($id)))->unique()->all()];
            }
            $this->linkBatch($rows, 'id');
        });
        DB::table('studio_designs')->chunkById(100, function ($designs) {
            $rows = [];
            foreach ($designs as $design) {
                $rows[] = [$design, StudioCollab::assetIds($this->decode($design->document, 'studio_designs', $design->id))];
            }
            $this->linkBatch($rows, 'uuid');
        });
    }

    private function decode(?string $json, string $table, int $id): array
    {
        $value = json_decode($json ?? '', true);
        if (! is_array($value)) {
            Log::warning('resources.backfill_invalid_json', ['table' => $table, 'id' => $id]);

            return [];
        }

        return $value;
    }

    private function linkBatch(array $rows, string $key): void
    {
        $brands = DB::table('brands')->whereIn('id', array_map(fn ($row) => $row[0]->brand_id, $rows))->pluck('user_id', 'id');
        $references = collect($rows)->pluck(1)->flatten()->unique();
        foreach ($references->chunk(300) as $chunk) {
            $media = DB::table('media_assets')->whereIn($key, $chunk)->get(['id', 'uuid', 'user_id'])->keyBy($key);
            $links = [];
            foreach ($rows as [$source, $ids]) {
                if ($brands->get($source->brand_id) !== $source->user_id) {
                    continue;
                }
                foreach ($ids as $id) {
                    $asset = $media->get($id);
                    if ($asset && $asset->user_id === $source->user_id) {
                        $links[$source->brand_id.':'.$asset->id] = ['user_id' => $source->user_id, 'brand_id' => $source->brand_id, 'media_asset_id' => $asset->id,
                            'created_at' => now(), 'updated_at' => now(), 'resource_backfilled' => true];
                    }
                }
            }
            foreach (array_chunk($links, 100) as $batch) {
                DB::table('studio_assets')->insertOrIgnore($batch);
            }
        }
    }
}
