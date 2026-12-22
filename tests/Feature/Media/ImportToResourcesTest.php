<?php

use App\Jobs\ImportRemoteMedia;
use App\Mcp\Abilities;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\ResourceFolder;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use App\Services\Media\DriveFileSource;
use App\Services\Media\ResourceLibrary;
use App\Services\Media\UrlGuard;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\McpClient;

uses(McpClient::class);

/** N-RE-22: importar a la carpeta abierta de Recursos por la web, la API y el MCP. Sin red: DNS inyectado y `Http::fake`. */
beforeEach(function () {
    Storage::fake('local');
    config(['filesystems.media' => 'local', 'services.giphy.api_key' => 'clave', 'services.google.client_id' => 'cid', 'services.google.picker_api_key' => 'pk', 'services.google.picker_app_id' => '1']);
    Http::preventStrayRequests();
    app()->instance(UrlGuard::class, new UrlGuard(fn () => ['93.184.216.34']));
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $folder = fn (Brand $brand) => ResourceFolder::forceCreate(['user_id' => $brand->user_id, 'brand_id' => $brand->id, 'name' => 'Verano']);
    $this->folder = $folder($this->brand);
    $this->other = Brand::factory()->for(User::factory()->create())->create();
    $this->otherFolder = $folder($this->other);
    $this->image = (string) file_get_contents(base_path('tests/Fixtures/images/astronaut.png'));
    $this->abilities = [Abilities::MEDIA_WRITE, Abilities::RESOURCES_WRITE];
    /** Pide la importación por el canal y devuelve el código HTTP (el MCP lo da en el texto del error). */
    $this->import = function (string $channel, array $destination, ?array $abilities = null): int {
        $data = ['url' => 'https://cdn.example.com/foto.png'] + $destination;
        if ($channel === 'web') {
            return $this->actingAs($this->user)->postJson(route('media.import-url'), $data)->status();
        }
        $key = $this->mcpKey($this->user, $abilities ?? $this->abilities);
        if ($channel === 'api') {
            app('auth')->forgetGuards();

            return $this->withToken($key)->postJson(route('api.media.import-url'), $data)->status();
        }
        [$error, $message] = $this->callTool($key, 'import_media_from_url', $data);

        return $error ? (str_starts_with((string) $message, '404') ? 404 : (str_contains((string) $message, 'permiso') ? 403 : 422)) : 202;
    };
    $this->run = function (): MediaAsset {
        $job = Queue::pushed(ImportRemoteMedia::class)->last();
        for ($pass = 0; $pass < 3 && MediaAsset::withoutUserScope()->find($job->assetId)->status === MediaAsset::STATUS_PENDING; $pass++) {
            app()->call([$job, 'handle']);
        }

        return MediaAsset::withoutUserScope()->findOrFail($job->assetId);
    };
    $this->links = fn (MediaAsset $asset) => StudioAsset::withoutUserScope()->where('media_asset_id', $asset->id)->get(['brand_id', 'folder_id'])->toArray();
});

test('la importación termina en la marca y la carpeta pedidas', function (string $channel) {
    Queue::fake();
    Http::fake(['cdn.example.com/*' => fn () => Http::response($this->image, 200, ['Content-Type' => 'image/png'])]);

    expect(($this->import)($channel, ['brand_id' => $this->brand->uuid, 'folder_id' => $this->folder->uuid]))->toBe(202);
    $asset = ($this->run)();
    expect($asset->status)->toBe('listo')
        ->and(($this->links)($asset))->toBe([['brand_id' => $this->brand->id, 'folder_id' => $this->folder->id]]);

    expect(($this->import)($channel, ['brand_id' => $this->brand->uuid]))->toBe(202)
        ->and(($this->links)(($this->run)()))->toBe([['brand_id' => $this->brand->id, 'folder_id' => null]]);

    expect(($this->import)($channel, []))->toBe(202)->and(($this->links)(($this->run)()))->toBe([]);
})->with(['web', 'api', 'mcp']);

test('una marca o carpeta ajena responde 404 y una carpeta sin marca, 422, sin crear nada', function (string $channel) {
    Queue::fake();
    Http::fake();
    foreach ([
        [['brand_id' => $this->other->uuid], 404],
        [['brand_id' => (string) Str::uuid()], 404],
        [['brand_id' => $this->brand->uuid, 'folder_id' => $this->otherFolder->uuid], 404],
        [['brand_id' => $this->brand->uuid, 'folder_id' => (string) Str::uuid()], 404],
        [['folder_id' => $this->folder->uuid], 422],
        [['brand_id' => 'no'], 422],
    ] as [$destination, $status]) {
        expect(($this->import)($channel, $destination))->toBe($status);
    }
    expect(MediaAsset::withoutUserScope()->count())->toBe(0);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
})->with(['web', 'api', 'mcp']);

test('guardar en una marca exige además resources:write', function (string $channel) {
    Queue::fake();
    expect(($this->import)($channel, ['brand_id' => $this->brand->uuid], [Abilities::MEDIA_WRITE]))->toBe(403)
        ->and(MediaAsset::withoutUserScope()->count())->toBe(0)
        ->and(($this->import)($channel, [], [Abilities::MEDIA_WRITE]))->toBe(202);
})->with(['api', 'mcp']);

test('Drive y Giphy también guardan en la carpeta abierta y rechazan una ajena antes de llamar a nadie', function (string $route, array $data) {
    Queue::fake();
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['aud' => 'cid', 'scope' => DriveFileSource::SCOPE]),
        'www.googleapis.com/*' => fn (Request $request) => str_contains($request->url(), 'alt=media')
            ? Http::response($this->image, 200, ['Content-Type' => 'image/png'])
            : Http::response(['name' => 'foto.png', 'mimeType' => 'image/png', 'size' => (string) strlen($this->image)]),
        'api.giphy.com/*' => Http::response(['data' => ['id' => 'abc', 'title' => 'x', 'rating' => 'g', 'images' => ['original_mp4' => ['mp4' => 'https://media2.giphy.com/media/abc/giphy.mp4'], 'fixed_width_small' => ['url' => 'https://media2.giphy.com/media/abc/100w.gif', 'width' => '1', 'height' => '1']]]]),
        'media2.giphy.com/*' => Http::response($this->image, 200, ['Content-Type' => 'image/png']),
    ]);
    $this->actingAs($this->user);

    $this->postJson(route($route), $data + ['brand_id' => $this->other->uuid])->assertNotFound();
    $this->postJson(route($route), $data + ['folder_id' => $this->folder->uuid])->assertUnprocessable();
    Http::assertNothingSent();
    $this->postJson(route($route), $data + ['brand_id' => $this->brand->uuid, 'folder_id' => $this->folder->uuid])->assertAccepted();
    expect(($this->links)(($this->run)()))->toBe([['brand_id' => $this->brand->id, 'folder_id' => $this->folder->id]]);
})->with([
    'Drive' => ['media.import-drive', ['file_id' => 'FILE_1', 'access_token' => 'ya29.token']],
    'Giphy' => ['media.import-gif', ['url' => 'https://media2.giphy.com/media/abc/giphy.mp4']],
]);

test('si el destino desaparece mientras se descarga, el archivo no se pierde', function () {
    Queue::fake();
    Http::fake(['cdn.example.com/*' => fn () => Http::response($this->image, 200, ['Content-Type' => 'image/png'])]);
    $destination = ['brand_id' => $this->brand->uuid, 'folder_id' => $this->folder->uuid];

    ($this->import)('web', $destination);
    $this->folder->delete();
    expect(($this->links)(($this->run)()))->toBe([['brand_id' => $this->brand->id, 'folder_id' => null]]);

    ($this->import)('web', ['brand_id' => $this->brand->uuid]);
    $this->brand->delete();
    $asset = ($this->run)();
    expect($asset->status)->toBe('listo')->and(($this->links)($asset))->toBe([]);
});

test('una descarga que empieza de cero conserva el destino', function () {
    Queue::fake();
    $half = intdiv(strlen($this->image), 2);
    $calls = 0;
    Http::fake(['cdn.example.com/*' => function () use (&$calls, $half) {
        // Primero un tramo; luego el servidor ignora `Range` y hay que volver a empezar.
        return ++$calls === 1
            ? Http::response(substr($this->image, 0, $half), 206, ['Content-Type' => 'image/png', 'Content-Range' => 'bytes 0-'.($half - 1).'/'.strlen($this->image)])
            : Http::response($this->image, 200, ['Content-Type' => 'image/png']);
    }]);

    ($this->import)('web', ['brand_id' => $this->brand->uuid, 'folder_id' => $this->folder->uuid]);
    $asset = ($this->run)();
    expect($asset->import_state['restarts'])->toBe(1)
        ->and(($this->links)($asset))->toBe([['brand_id' => $this->brand->id, 'folder_id' => $this->folder->id]]);
});

test('Recursos recibe las importaciones en curso y fallidas de la marca, y las fuentes configuradas', function () {
    $import = fn (string $name, string $status, ?Brand $brand, array $extra = []) => MediaAsset::factory()->for($this->user)->create($extra + [
        'original_name' => $name, 'status' => $status, 'source' => 'url',
        'import_state' => ['bytes' => 5, 'total' => 10] + ($brand ? ['resource' => ['brand_id' => $brand->uuid, 'folder_id' => $this->folder->uuid]] : []),
    ]);
    $import('curso.png', 'pendiente', $this->brand);
    $import('fallo.png', 'invalido', $this->brand, ['error' => 'El servidor respondió 404.']);
    $import('lista.png', 'listo', $this->brand);
    $import('otra.png', 'pendiente', Brand::factory()->for($this->user)->create());
    $import('suelta.png', 'pendiente', null);

    $page = $this->actingAs($this->user)->getJson("/brands/{$this->brand->uuid}/resources")->assertOk();
    $imports = collect($page->json('imports'))->sortBy('name')->values();
    expect($imports->pluck('name')->all())->toBe(['curso.png', 'fallo.png'])
        ->and($imports[0])->toMatchArray(['status' => 'pendiente', 'bytes' => 5, 'total' => 10, 'folder_id' => $this->folder->uuid])
        ->and($imports[1]['error'])->toBe('El servidor respondió 404.');
    $this->get("/brands/{$this->brand->uuid}/resources")->assertInertia(fn ($inertia) => $inertia
        ->has('initial.imports', 2)->where('drivePicker.api_key', 'pk')->where('giphy.enabled', true));
});

test('el archivo importado espera a los cambios del árbol antes de leer su carpeta', function () {
    $asset = MediaAsset::factory()->for($this->user)->create(['import_state' => ['resource' => ['brand_id' => $this->brand->uuid, 'folder_id' => $this->folder->uuid]]]);
    DB::enableQueryLog();
    DB::transaction(fn () => app(ResourceLibrary::class)->linkImported($asset));
    $queries = array_column(DB::getQueryLog(), 'query');

    expect($queries[0])->toStartWith('update "brands"')
        ->and(($this->links)($asset))->toBe([['brand_id' => $this->brand->id, 'folder_id' => $this->folder->id]]);
});
