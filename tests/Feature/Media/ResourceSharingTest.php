<?php

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\ResourceFolder;
use App\Models\SmartLink;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use App\Services\MediaUploadService;
use Tests\Support\McpClient;

uses(McpClient::class);

/** N-RE-23: un archivo en los Recursos de varias marcas propias. La marca de la ruta es la de destino. */
beforeEach(function () {
    $this->user = User::factory()->create();
    [$this->first, $this->second] = Brand::factory()->count(2)->for($this->user)->create()->all();
    $this->folder = ResourceFolder::forceCreate(['user_id' => $this->user->id, 'brand_id' => $this->second->id, 'name' => 'Logotipos']);
    $this->file = MediaAsset::factory()->for($this->user)->create(['size' => 100]);
    StudioAsset::create(['user_id' => $this->user->id, 'brand_id' => $this->first->id, 'media_asset_id' => $this->file->id]);
    $this->links = fn () => StudioAsset::withoutUserScope()->where('media_asset_id', $this->file->id)->orderBy('brand_id')->pluck('folder_id', 'brand_id')->all();
    /** Lote sobre los Recursos de una marca por el canal indicado; devuelve el estado de cada archivo. */
    $this->batch = function (string $channel, Brand $brand, string $operation, array $data = [], ?MediaAsset $file = null): array {
        $data += ['operation' => $operation, 'media_ids' => [($file ?? $this->file)->uuid]];
        if ($channel === 'web') {
            $response = $this->actingAs($this->user)->postJson("/brands/{$brand->uuid}/resources/batch", $data);

            return array_column($response->json('results') ?? [], 'status') ?: [$response->status()];
        }
        $key = $this->mcpKey($this->user, ['resources:batch']);
        if ($channel === 'api') {
            app('auth')->forgetGuards();
            $response = $this->withToken($key)->postJson("/api/v1/brands/{$brand->uuid}/resources/batch", $data);

            return array_column($response->json('results') ?? [], 'status') ?: [$response->status()];
        }
        [, $result] = $this->callTool($key, 'manage_resources', ['action' => 'batch', 'brand_id' => $brand->uuid] + $data);

        return is_array($result) ? array_column($result['results'], 'status') : [(int) $result];
    };
});

test('un archivo se añade a otra marca propia por los tres canales y sigue siendo uno', function (string $channel) {
    $before = app(MediaUploadService::class)->quota($this->user)['used'];

    expect(($this->batch)($channel, $this->second, 'attach', ['parent_id' => null]))->toBe([200])
        ->and(($this->links)())->toBe([$this->first->id => null, $this->second->id => null])
        ->and(MediaAsset::withoutUserScope()->count())->toBe(1)
        ->and(app(MediaUploadService::class)->quota($this->user)['used'])->toBe($before);
    // Repetirlo no duplica el vínculo ni lo cambia de carpeta.
    expect(($this->batch)($channel, $this->second, 'attach', ['parent_id' => $this->folder->uuid]))->toBe([200])
        ->and(($this->links)())->toBe([$this->first->id => null, $this->second->id => null]);
})->with(['web', 'api', 'mcp']);

test('la carpeta de destino es de la marca que recibe el archivo', function () {
    expect(($this->batch)('web', $this->second, 'attach', ['parent_id' => $this->folder->uuid]))->toBe([200])
        ->and(($this->links)())->toBe([$this->first->id => null, $this->second->id => $this->folder->id]);
    $this->actingAs($this->user)->postJson("/brands/{$this->first->uuid}/resources/actions", ['action' => 'attach', 'media_id' => $this->file->uuid, 'parent_id' => $this->folder->uuid])->assertNotFound();
});

test('una marca o un archivo ajenos responden 404', function (string $channel) {
    $stranger = User::factory()->create();
    $brand = Brand::factory()->for($stranger)->create();
    $file = MediaAsset::factory()->for($stranger)->create();

    expect(($this->batch)($channel, $brand, 'attach', ['parent_id' => null]))->toBe([404])
        ->and(($this->batch)($channel, $this->second, 'attach', ['parent_id' => null], $file))->toBe([404])
        ->and(StudioAsset::withoutUserScope()->count())->toBe(1);
})->with(['web', 'api', 'mcp']);

test('quitar y los usos siguen siendo de cada marca', function () {
    ($this->batch)('web', $this->second, 'attach', ['parent_id' => null]);
    SmartLink::forceCreate(['user_id' => $this->user->id, 'brand_id' => $this->second->id, 'slug' => 'segunda', 'title' => 'Enlaces', 'avatar_media_id' => $this->file->id]);

    expect(($this->batch)('web', $this->second, 'unlink'))->toBe([409])
        ->and(($this->batch)('web', $this->first, 'unlink'))->toBe([200])
        ->and(($this->links)())->toBe([$this->second->id => null]);
});
