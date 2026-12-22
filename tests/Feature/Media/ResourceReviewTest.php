<?php

use App\Http\Requests\ResourceBatchRequest;
use App\Mcp\Tools\ManageResources;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\ResourceFolder;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Tests\Support\McpClient;

uses(McpClient::class);

/** Límites y alcance del listado de Recursos. */
beforeEach(function () {
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->folder = ResourceFolder::forceCreate(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'name' => 'Verano']);
    $this->file = function (string $name, ?ResourceFolder $folder = null) {
        $asset = MediaAsset::factory()->for($this->user)->create(['original_name' => $name]);
        StudioAsset::create(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'media_asset_id' => $asset->id, 'folder_id' => $folder?->id]);

        return $asset;
    };
    $this->names = fn (string $query) => collect($this->actingAs($this->user)->getJson("/brands/{$this->brand->uuid}/resources?".$query)->assertOk()->json('media'))->pluck('name')->sort()->values()->all();
});

test('pedir el estado por defecto no amplía el listado de la raíz a toda la marca', function () {
    ($this->file)('raiz.jpg');
    ($this->file)('verano.jpg', $this->folder);

    expect(($this->names)(''))->toBe(['raiz.jpg'])
        ->and(($this->names)('status=listo'))->toBe(['raiz.jpg'])
        ->and(($this->names)('status=todos'))->toBe(['raiz.jpg', 'verano.jpg']);
    [, $listed] = $this->callTool($this->mcpKey($this->user, ['media:read']), 'list_media', ['brand_id' => $this->brand->uuid, 'status' => 'listo']);
    expect(array_column($listed['media'], 'name'))->toBe(['raiz.jpg']);
});

test('el listado se puede limitar a unos archivos concretos dentro de la carpeta', function () {
    $wanted = ($this->file)('buscada.jpg');
    ($this->file)('otra.jpg');
    $elsewhere = ($this->file)('verano.jpg', $this->folder);

    expect(($this->names)(http_build_query(['ids' => [$wanted->uuid, $elsewhere->uuid]])))->toBe(['buscada.jpg']);
    $this->getJson("/brands/{$this->brand->uuid}/resources?ids[]=1")->assertUnprocessable()->assertJsonValidationErrors('ids.0');
});

test('el máximo de vídeo depende del disco y se puede cambiar', function (array $env, int $expected) {
    $before = array_intersect_key($_SERVER, ['MEDIA_DISK' => 1, 'MEDIA_MAX_VIDEO_BYTES' => 1]);
    unset($_SERVER['MEDIA_MAX_VIDEO_BYTES']);
    try {
        foreach ($env as $key => $value) {
            $_SERVER[$key] = $value;
        }
        expect((require config_path('media.php'))['max_bytes']['video'])->toBe($expected);
    } finally {
        unset($_SERVER['MEDIA_DISK'], $_SERVER['MEDIA_MAX_VIDEO_BYTES']);
        $_SERVER = $before + $_SERVER;
    }
})->with([
    'local' => [['MEDIA_DISK' => 'local'], 512 * 1024 ** 2],
    'r2' => [['MEDIA_DISK' => 'r2'], 4 * 1024 ** 3],
    'ajustado' => [['MEDIA_DISK' => 'local', 'MEDIA_MAX_VIDEO_BYTES' => '1000'], 1000],
]);

test('la reserva dice el máximo y Recursos lo muestra antes de subir', function () {
    config(['media.max_bytes.video' => 512 * 1024 ** 2]);
    $url = "/brands/{$this->brand->uuid}/resources";

    $this->actingAs($this->user)->postJson($url.'/uploads', ['name' => 'largo.mp4', 'mime' => 'video/mp4', 'size' => 512 * 1024 ** 2 + 1])
        ->assertUnprocessable()->assertJsonPath('errors.size.0', 'El fichero supera el tamaño máximo permitido para vídeos: 512 MB.');
    $this->get($url)->assertInertia(fn ($page) => $page->component('Resources/Index')->where('limits', config('media.max_bytes')));
});

test('la ayuda de MCP dice el cupo real de lotes', function () {
    $help = app(ManageResources::class)->schema(new JsonSchemaTypeFactory)['media_ids']->toArray()['description'];

    expect($help)->toContain('30 lotes por minuto')->not->toContain('Diez');
    foreach (array_diff(ResourceBatchRequest::OPERATIONS, ['compose']) as $operation) {
        expect($help)->toContain($operation);
    }
});
