<?php

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\ResourceFolder;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use App\Services\Media\ResourceLibrary;
use App\Services\Media\ResourceUploads;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

test('dos conexiones serializan movimientos opuestos, un destino eliminado y reservas entre marcas', function () {
    $file = tempnam(sys_get_temp_dir(), 'resource-race-');
    $config = array_replace(config('database.connections.sqlite'), ['database' => $file, 'journal_mode' => 'WAL', 'busy_timeout' => 1]);
    config(['database.connections.resource_first' => $config, 'database.connections.resource_second' => $config, 'media.quota_bytes' => 100]);
    try {
        DB::usingConnection('resource_first', function () {
            $this->artisan('migrate', ['--database' => 'resource_first', '--force' => true])->assertSuccessful();
            $user = User::factory()->create();
            $brand = Brand::factory()->for($user)->create();
            $secondBrand = Brand::factory()->for($user)->create();
            $change = fn ($data) => app(ResourceLibrary::class)->change($user, $brand, $data);
            $reserve = fn ($brand) => app(ResourceUploads::class)->start($user, $brand, ['name' => 'foto.png', 'mime' => 'image/png', 'size' => 60], true);
            // Mantiene abierta la primera escritura. La segunda conexión tiene un timeout de 1 ms:
            // observamos la contención sin temporizadores ni depender del planificador del sistema.
            $interleave = function ($first, $second) {
                DB::transaction(function () use ($first, $second) {
                    $first();
                    expect(fn () => DB::usingConnection('resource_second', $second))->toThrow(QueryException::class, 'locked');
                });

                return fn () => DB::usingConnection('resource_second', $second);
            };
            $a = $change(['action' => 'create_folder', 'name' => 'A'])['id'];
            $b = $change(['action' => 'create_folder', 'name' => 'B'])['id'];
            $retry = $interleave(fn () => $change(['action' => 'move_folder', 'folder_id' => $a, 'parent_id' => $b]),
                fn () => $change(['action' => 'move_folder', 'folder_id' => $b, 'parent_id' => $a]));
            expect($retry)->toThrow(ValidationException::class);
            $root = ResourceFolder::ownedBy($user)->where('uuid', $b)->firstOrFail();
            expect($root->parent_id)->toBeNull()->and(ResourceFolder::ownedBy($user)->where('uuid', $a)->value('parent_id'))->toBe($root->id);

            $retry = $interleave(fn () => $reserve($brand), fn () => $reserve($secondBrand));
            expect($retry)->toThrow(ValidationException::class)->and(MediaAsset::ownedBy($user)->count())->toBe(1);

            $asset = MediaAsset::factory()->for($user)->create();
            $change(['action' => 'attach', 'media_id' => $asset->uuid, 'parent_id' => $b]);
            $retry = $interleave(fn () => $change(['action' => 'delete_folder', 'folder_id' => $a]),
                fn () => $change(['action' => 'move_media', 'media_id' => $asset->uuid, 'parent_id' => $a]));
            expect($retry)->toThrow(HttpException::class, 'ya no existe')->and(StudioAsset::ownedBy($user)->sole()->folder_id)->toBe($root->id);
        });
    } finally {
        DB::purge('resource_second');
        DB::purge('resource_first');
        unlink($file);
    }
});

test('deshacer la migración revierte solo los vínculos históricos creados por ella', function () {
    $file = tempnam(sys_get_temp_dir(), 'resource-rollback-');
    config(['database.connections.resource_rollback' => array_replace(config('database.connections.sqlite'), ['database' => $file])]);
    try {
        DB::usingConnection('resource_rollback', function () {
            $this->artisan('migrate', ['--database' => 'resource_rollback', '--force' => true])->assertSuccessful();
            $migration = require database_path('migrations/2026_12_11_000001_backfill_resource_links.php');
            $migration->down();
            $owner = User::factory()->create();
            $brand = Brand::factory()->for($owner)->create();
            $post = Post::factory()->for($owner)->for($brand)->create();
            $assets = MediaAsset::factory()->for($owner)->count(2)->create();
            foreach ($assets as $position => $asset) {
                $post->media()->attach($asset->id, ['position' => $position]);
            }
            StudioAsset::create(['brand_id' => $brand->id, 'user_id' => $owner->id, 'media_asset_id' => $assets[0]->id]);
            $migration->up();
            expect(StudioAsset::ownedBy($owner)->count())->toBe(2);
            $migration->down();
            expect(StudioAsset::ownedBy($owner)->pluck('media_asset_id')->all())->toBe([$assets[0]->id])
                ->and(MediaAsset::ownedBy($owner)->count())->toBe(2);
        });
    } finally {
        DB::purge('resource_rollback');
        unlink($file);
    }
});
