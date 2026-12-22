<?php

use App\Jobs\Studio\RenderStudioDesign;
use App\Mcp\Servers\SchedulerServer;
use App\Models\Brand;
use App\Models\BrandCollaborator;
use App\Models\MediaAsset;
use App\Models\Studio\DesignExport;
use App\Models\Studio\DesignRevision;
use App\Models\Studio\StudioFont;
use App\Models\User;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioPresets;
use App\Services\Studio\StudioService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\McpClient;

uses(McpClient::class);

beforeEach(function () {
    if (! Route::has('api.studio.designs.index') && is_file(base_path('routes/studio-api.php'))) {
        Route::middleware('api')->group(base_path('routes/studio-api.php'));
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->design = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Diseño API', 'document' => StudioDocument::blank()]);
    $this->key = $this->mcpKey($this->user, ['designs:read', 'designs:write', 'stats:read']);
});

function studioApiHeaders(string $key): array
{
    app('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$key];
}

test('Studio API: bearer and scoped abilities protect shared design services', function () {
    $url = '/api/v1/brands/'.$this->brand->uuid.'/designs';
    $this->getJson($url)->assertUnauthorized();
    $readKey = $this->mcpKey($this->user, ['designs:read']);
    $this->getJson($url, studioApiHeaders($readKey))->assertOk()->assertJsonPath('designs.0.name', 'Diseño API');
    $this->postJson($url, ['name' => 'Denegado', 'document' => StudioDocument::blank()], studioApiHeaders($readKey))->assertForbidden();
    $created = $this->postJson($url, ['name' => 'Creado', 'document' => StudioDocument::blank()], studioApiHeaders($this->key))
        ->assertCreated()->assertJsonPath('revision', 1)->json();
    $this->patchJson('/api/v1/designs/'.$created['id'], ['name' => 'Actualizado', 'document' => StudioDocument::blank(), 'revision' => 1], studioApiHeaders($this->key))->assertOk()->assertJsonPath('revision', 2);
    $this->patchJson('/api/v1/designs/'.$created['id'], ['name' => 'Viejo', 'document' => StudioDocument::blank(), 'revision' => 1], studioApiHeaders($this->key))->assertConflict();
});

test('Studio API: ownership, kit, registered assets and archive follow the native contract', function () {
    $url = '/api/v1/designs/'.$this->design->uuid;
    $foreign = $this->mcpKey(User::factory()->create(), ['*']);
    $this->getJson($url, studioApiHeaders($foreign))->assertNotFound();
    $this->getJson($url, studioApiHeaders($this->key))->assertOk()->assertJsonPath('document', StudioDocument::blank())->assertJsonPath('exports', []);
    $kitUrl = '/api/v1/brands/'.$this->brand->uuid.'/brand-kit';
    $this->putJson($kitUrl, ['palette' => ['#ff0000']], studioApiHeaders($this->key))->assertOk()->assertJsonPath('palette', ['#ff0000']);
    $this->getJson('/api/v1/brands/'.$this->brand->uuid.'/design-assets', studioApiHeaders($this->key))->assertOk()->assertJsonPath('assets', []);
    $this->deleteJson($url, [], studioApiHeaders($this->key))->assertOk();
    $this->postJson($url.'/restore', [], studioApiHeaders($this->key))->assertOk()->assertJsonPath('id', $this->design->uuid);
    $this->postJson($url.'/duplicate', [], studioApiHeaders($this->key))->assertCreated()->assertJsonPath('revision', 1);
});

test('Studio API: boolean query filters accept their OpenAPI wire representation', function () {
    app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Plantilla', 'document' => StudioDocument::blank(), 'is_template' => true]);
    $url = '/api/v1/brands/'.$this->brand->uuid.'/designs?templates=true&archived=false';
    $this->getJson($url, studioApiHeaders($this->key))->assertOk()->assertJsonCount(1, 'designs')->assertJsonPath('designs.0.name', 'Plantilla');
});

test('Studio API: analytics shares metrics service and preserves unavailable values', function () {
    $url = '/api/v1/brands/'.$this->brand->uuid.'/analytics?from=2026-10-01&to=2026-10-05';
    $this->getJson($url, studioApiHeaders($this->mcpKey($this->user, ['designs:read'])))->assertForbidden();
    $response = $this->getJson($url, studioApiHeaders($this->key))->assertOk()->assertJsonPath('period.from', '2026-10-01');
    expect(collect($response->json('cards'))->firstWhere('key', 'views')['total'])->toBeNull();
    $this->getJson(str_replace('2026-10-05', '2026-09-01', $url), studioApiHeaders($this->key))->assertUnprocessable();
});

test('Studio MCP: native tools are discoverable across tools list pagination', function () {
    $names = [];
    $descriptions = [];
    $collaboratorsSchema = null;
    $cursor = null;
    do {
        $page = $this->rpc($this->key, 'tools/list', $cursor ? ['cursor' => $cursor] : [])->assertOk()->json('result');
        if ($names === []) {
            expect($page['tools'])->toHaveCount(30)->and($page['nextCursor'])->not->toBeNull();
        }
        $names = [...$names, ...array_column($page['tools'], 'name')];
        $descriptions += array_column($page['tools'], 'description', 'name');
        $getDesign = collect($page['tools'])->firstWhere('name', 'get_design');
        if ($getDesign) {
            expect($getDesign['inputSchema']['properties'])->toHaveKeys(['sort', 'date_from', 'date_to', 'min_size', 'max_size', 'unused', 'origin']);
        }
        $collaborators = collect($page['tools'])->firstWhere('name', 'manage_brand_collaborators');
        if ($collaborators !== null) {
            $collaboratorsSchema = $collaborators['inputSchema']['properties']['role']['enum'];
        }
        $cursor = $page['nextCursor'] ?? null;
    } while ($cursor !== null);
    expect($collaboratorsSchema)->toBe(['approver']);
    $registeredTools = (new ReflectionClass(SchedulerServer::class))->getDefaultProperties()['tools'];
    expect($names)->toHaveCount(count($registeredTools))->toContain('list_designs', 'get_design', 'create_design', 'update_design', 'export_design', 'manage_brand_kit', 'attach_design_asset', 'manage_design', 'manage_design_export', 'manage_design_captions', 'manage_design_folder', 'manage_studio_font', 'process_studio_image', 'manage_studio_audio', 'manage_studio_dataset')
        ->and(count($names))->toBe(count(array_unique($names)))->and(array_count_values($names)['get_stats'])->toBe(1);
    $instructions = $this->rpc($this->key, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']])->assertOk()->json('result.instructions');
    expect($instructions)->toContain('list_designs', 'attach_design_asset', 'nextCursor', 'manage_studio_font', 'process_studio_image', 'font_id');
    foreach (['create_design', 'update_design'] as $tool) {
        expect($descriptions[$tool])->toContain('fontWeight', '100-900', 'font_id');
    }
    expect($descriptions['manage_studio_font'])->toContain('Prefiere import_url')
        ->and($instructions)->toContain('fontWeight', '100-900', 'preview_design', 'import_url');
});

test('Studio MCP: create_design creates a multipage system template at revision one', function (string $template, int $pages) {
    [$error, $design] = $this->callTool($this->key, 'create_design', [
        'brand_id' => $this->brand->uuid, 'name' => 'Ideas de publicación', 'template' => $template,
    ]);

    expect($error)->toBeFalse(is_string($design) ? $design : '')
        ->and($design['revision'])->toBe(1)
        ->and($design['document']['width'])->toBe(1080)
        ->and($design['document']['height'])->toBe(1350)
        ->and($design['document']['pages'])->toHaveCount($pages)
        ->and(array_column($design['document']['pages'][0]['elements'], 'name'))->toContain('Titular', 'Apoyo');
})->with([['educativo-carrusel', 3], ['resultados-del-mes', 4], ['coleccion-producto', 3]]);

test('Studio MCP: create_design applies the stored brand kit to a system template', function () {
    app(StudioService::class)->updateKit($this->user, $this->brand, [
        'palette' => ['#04060f', '#00ff88', '#ff2d9b', '#00d4ff', '#ff6b35', '#7b5ea7', '#ffffff'],
        'fonts' => ['Space Grotesk', 'DM Sans'],
    ]);
    [$error, $design] = $this->callTool($this->key, 'create_design', [
        'brand_id' => $this->brand->uuid, 'name' => 'Edición oscura', 'template' => 'editorial-cuadrado',
    ]);

    expect($error)->toBeFalse(is_string($design) ? $design : '');
    $page = $design['document']['pages'][0];
    $fields = array_column($page['elements'], null, 'name');
    expect($page['background'])->toBe('#04060f')
        ->and($fields['Titular']['fill'])->toBe('#ffffff')
        ->and($fields['Titular']['fontFamily'])->toBe('Space Grotesk')
        ->and($fields['Apoyo']['fontFamily'])->toBe('DM Sans');
});

test('Studio MCP: create_design matches the shared template font roles', function () {
    $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/studio/template-font-roles.json')), true, flags: JSON_THROW_ON_ERROR);
    $ids = [];
    foreach ($fixture['privateFonts'] as $entry) {
        $id = $entry['id'];
        unset($entry['id']);
        $ids[$id] = StudioFont::create($entry + ['brand_id' => $this->brand->id, 'user_id' => $this->user->id, 'name' => "Fixture $id",
            'mime' => 'font/woff2', 'format' => 'woff2', 'size' => 20, 'sha256' => str_repeat('a', 64),
            'source_sha256' => str_repeat('a', 64), 'disk' => 'local', 'path' => "fixture-$id.woff2"])->uuid;
    }

    foreach ($fixture['cases'] as $case) {
        $kit = $fixture['kit'];
        $kit['fonts'] = $case['fonts'] ?? $kit['fonts'];
        $kit['font_ids'] = isset($case['fonts']) ? array_fill(0, count($kit['fonts']), null) : array_map(fn ($id) => $ids[$id], $kit['font_ids']);
        app(StudioService::class)->updateKit($this->user, $this->brand, $kit);
        [$error, $design] = $this->callTool($this->key, 'create_design', [
            'brand_id' => $this->brand->uuid, 'name' => $case['name'], 'template' => $case['template'],
        ]);

        expect($error)->toBeFalse(is_string($design) ? $design : '');
        $layers = array_column($design['document']['pages'][0]['elements'], null, 'name');
        foreach ($case['expected'] as $name => $style) {
            expect([$layers[$name]['fontFamily'], $layers[$name]['fontWeight']])->toBe($style, $case['name'].' '.$name);
            expect($layers[$name])->not->toHaveKey('font_id');
        }
        if ($case['name'] === 'aipocalipsis') {
            // Isolate the document's implicit selections from explicit kit references stored by snapshots.
            app(StudioService::class)->updateKit($this->user, $this->brand, ['font_ids' => [null, null]]);
            $document = StudioDocument::blank();
            $document['pages'][0]['elements'] = [$layers['Titular'], $layers['Apoyo']];
            $copy = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Title and support', 'document' => $document]);
            $revision = DesignRevision::where('design_id', $copy->id)->sole();
            $usages = DB::table('studio_font_usages')->where('revision_id', $revision->id)->pluck('font_id');
            expect($usages->all())->toBe([StudioFont::where('uuid', $ids[2])->value('id')]);
        }
    }
});

test('Studio MCP: create_design rejects ambiguous or unknown template requests', function (array $input) {
    [$error, $message] = $this->callTool($this->key, 'create_design', [
        'brand_id' => $this->brand->uuid, 'name' => 'Selección inválida',
    ] + $input);

    expect($error)->toBeTrue()->and($message)->toContain('template');
    if ($input === ['template' => 'plantilla-inexistente']) {
        expect($message)->toContain('educativo-carrusel');
    }
})->with([
    'unknown' => [['template' => 'plantilla-inexistente']],
    'document' => [['template' => 'educativo-carrusel', 'document' => StudioDocument::blank()]],
    'preset' => [['template' => 'educativo-carrusel', 'preset' => 'instagram_feed']],
]);

test('Studio MCP: create_design resolves dimensions from a preset and preserves content', function () {
    $document = StudioDocument::blank();
    unset($document['width'], $document['height']);
    $document['pages'][0]['background'] = '#ff0000';

    [$error, $design] = $this->callTool($this->key, 'create_design', [
        'brand_id' => $this->brand->uuid, 'name' => 'Preset de feed', 'preset' => 'instagram_feed', 'document' => $document,
    ]);

    expect($error)->toBeFalse(is_string($design) ? $design : '')
        ->and($design['revision'])->toBe(1)
        ->and($design['document']['width'])->toBe(1080)
        ->and($design['document']['height'])->toBe(1350)
        ->and($design['document']['pages'])->toBe($document['pages']);
});

test('Studio MCP: create_design accepts matching or partially specified preset dimensions', function (array $dimensions) {
    $document = $dimensions + array_diff_key(StudioDocument::blank(), array_flip(['width', 'height']));

    [$error, $design] = $this->callTool($this->key, 'create_design', [
        'brand_id' => $this->brand->uuid, 'name' => 'Preset de reel', 'preset' => 'instagram_reel', 'document' => $document,
    ]);

    expect($error)->toBeFalse(is_string($design) ? $design : '')
        ->and($design['document']['width'])->toBe(1080)
        ->and($design['document']['height'])->toBe(1920);
})->with([[['width' => 1080, 'height' => 1920]], [['height' => 1920]]]);

test('Studio MCP: create_design rejects a preset dimension conflict', function (array $dimensions, string $field) {
    [$error, $message] = $this->callTool($this->key, 'create_design', [
        'brand_id' => $this->brand->uuid, 'name' => 'Conflicto', 'preset' => 'instagram_story',
        'document' => $dimensions + StudioDocument::blank(1080, 1920),
    ]);

    expect($error)->toBeTrue()->and($message)->toContain("document.$field", 'instagram_story');
})->with([
    'width' => [['width' => 1000], 'width'],
    'height' => [['height' => 1080], 'height'],
    'null' => [['width' => null], 'width'],
]);

test('Studio MCP: create_design reports the supported keys for an invalid preset', function (mixed $preset) {
    [$error, $message] = $this->callTool($this->key, 'create_design', [
        'brand_id' => $this->brand->uuid, 'name' => 'Formato inválido', 'preset' => $preset, 'document' => StudioDocument::blank(),
    ]);

    expect($error)->toBeTrue()->and($message)->toContain('preset', 'instagram_feed', 'instagram_reel', 'youtube_thumbnail');
    foreach (app(StudioPresets::class)->all() as $valid) {
        expect($message)->toContain($valid['key']);
    }
})->with(['unknown' => 'not_a_format', 'null' => [null], 'array' => [['instagram_feed']]]);

test('Studio MCP: create_design still requires explicit dimensions without a preset', function () {
    $document = StudioDocument::blank();
    unset($document['width'], $document['height']);

    [$error, $message] = $this->callTool($this->key, 'create_design', [
        'brand_id' => $this->brand->uuid, 'name' => 'Sin formato', 'document' => $document,
    ]);

    expect($error)->toBeTrue()->and($message)->toContain('document.width');
});

test('Studio MCP: create_design advertises preset keys and sizes without relaxing update_design', function () {
    $tools = [];
    $cursor = null;
    do {
        $page = $this->rpc($this->key, 'tools/list', $cursor ? ['cursor' => $cursor] : [])->assertOk()->json('result');
        $tools += array_column($page['tools'], null, 'name');
        $cursor = $page['nextCursor'] ?? null;
    } while ($cursor !== null);

    $create = $tools['create_design'];
    $properties = $create['inputSchema']['properties'];
    expect($properties)->toHaveKeys(['preset', 'template'])
        ->and($properties['template']['enum'])->toContain('educativo-carrusel')
        ->and($properties['template']['description'])->toContain('educativo-carrusel (Guía educativa')
        ->and($create['inputSchema']['required'])->not->toContain('document')
        ->and($tools)->toHaveCount(67);
    $presets = app(StudioPresets::class)->all();
    expect($properties['preset']['enum'])->toBe(array_column($presets, 'key'))
        ->and($properties['document']['required'])->not->toContain('width', 'height')
        ->and($tools['update_design']['inputSchema']['properties']['document']['required'])->toContain('width', 'height');
    foreach ($presets as ['key' => $key, 'w' => $width, 'h' => $height]) {
        expect($properties['preset']['description'])->toContain("$key ({$width}×$height)");
    }
});

test('Studio MCP: server instructions explain how to choose preset dimensions', function () {
    $instructions = $this->rpc($this->key, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']])->assertOk()->json('result.instructions');
    expect($instructions)->toContain('create_design acepta template', 'create_design acepta preset', 'document.width', 'document.height');
});

test('Studio MCP: a brand approver reads its design without owner resources', function () {
    $reviewer = User::factory()->create();
    $grant = BrandCollaborator::query()->create([
        'brand_id' => $this->brand->id, 'owner_id' => $this->user->id,
        'user_id' => $reviewer->id, 'role' => BrandCollaborator::ROLE_APPROVER,
    ]);
    $key = $this->mcpKey($reviewer, ['designs:read']);
    [$error, $design] = $this->callTool($key, 'get_design', ['design_id' => $this->design->uuid]);
    expect($error)->toBeFalse()
        ->and($design['role'])->toBe('approver')
        ->and($design['document'])->toBe(StudioDocument::blank())
        ->and($design['assets'])->toBe([])
        ->and($design['exports'])->toBe([])
        ->and($design['kit']['palette'])->toBe([]);
    $grant->delete();

    [$error] = $this->callTool($key, 'get_design', ['design_id' => $this->design->uuid]);
    expect($error)->toBeTrue();
});

test('Studio MCP: una plantilla propia deja de serlo', function () {
    $template = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Tarifa', 'document' => StudioDocument::blank(), 'is_template' => true]);
    [$foreign] = $this->callTool($this->mcpKey(User::factory()->create()), 'manage_design', ['action' => 'untemplate', 'design_id' => $template->uuid]);
    expect($foreign)->toBeTrue()->and($template->refresh()->is_template)->toBeTrue();

    [$error, $result] = $this->callTool($this->key, 'manage_design', ['action' => 'untemplate', 'design_id' => $template->uuid]);
    expect($error)->toBeFalse()->and($result['design']['is_template'])->toBeFalse()->and($result['design']['revision'])->toBe(1);
});

test('Studio MCP: management duplicates independent revisions and restores only the owned archived design', function () {
    [$copyError, $copy] = $this->callTool($this->key, 'manage_design', ['action' => 'duplicate', 'design_id' => $this->design->uuid, 'name' => 'Copia MCP']);
    expect($copyError)->toBeFalse()->and($copy['id'])->not->toBe($this->design->id)->and($copy['revision'])->toBe(1);
    [, $changed] = $this->callTool($this->key, 'update_design', ['design_id' => $copy['id'], 'name' => 'Copia modificada', 'revision' => 1, 'document' => StudioDocument::blank()]);
    expect($changed['revision'])->toBe(2)->and($this->design->refresh()->revision)->toBe(1);
    Queue::fake();
    [, $export] = $this->callTool($this->key, 'export_design', ['design_id' => $copy['id'], 'revision' => 1, 'format' => 'png', 'pages' => ['page_1']]);
    [$archiveError, $archived] = $this->callTool($this->key, 'manage_design', ['action' => 'archive', 'design_id' => $copy['id']]);
    expect($archiveError)->toBeFalse()->and($archived['archived'])->toBeTrue();
    [$hidden] = $this->callTool($this->key, 'get_design', ['design_id' => $copy['id']]);
    expect($hidden)->toBeTrue();
    [$foreignRestore] = $this->callTool($this->mcpKey(User::factory()->create()), 'manage_design', ['action' => 'restore', 'design_id' => $copy['id']]);
    expect($foreignRestore)->toBeTrue();
    [$restoreError, $restored] = $this->callTool($this->key, 'manage_design', ['action' => 'restore', 'design_id' => $copy['id']]);
    expect($restoreError)->toBeFalse()->and($restored['revision'])->toBe(2);
    [, $read] = $this->callTool($this->key, 'get_design', ['design_id' => $copy['id']]);
    expect($read['exports'][0]['id'])->toBe($export['id'])->and($read['exports'][0]['revision'])->toBe(1);
    [$readOnlyError] = $this->callTool($this->mcpKey($this->user, ['designs:read']), 'manage_design', ['action' => 'archive', 'design_id' => $copy['id']]);
    [$invalidAction] = $this->callTool($this->key, 'manage_design', ['action' => 'publish', 'design_id' => $copy['id']]);
    expect($readOnlyError)->toBeTrue()->and($invalidAction)->toBeTrue();
});

test('Studio API: folders are private per brand and deletion keeps archived designs and snapshots', function () {
    $url = '/api/v1/brands/'.$this->brand->uuid.'/design-folders';
    $folder = $this->postJson($url, ['name' => 'Lanzamientos'], studioApiHeaders($this->key))->assertCreated()->json('folder');
    $this->getJson($url, studioApiHeaders($this->key))->assertOk()->assertJsonPath('folders.0.id', $folder['id']);
    $this->getJson($url, studioApiHeaders($this->mcpKey(User::factory()->create())))->assertNotFound();
    $this->postJson($url, ['name' => 'Denegada'], studioApiHeaders($this->mcpKey($this->user, ['designs:read'])))->assertForbidden();
    $created = $this->postJson('/api/v1/brands/'.$this->brand->uuid.'/designs', ['name' => 'En carpeta', 'folder_id' => $folder['id'], 'document' => StudioDocument::blank()], studioApiHeaders($this->key))->assertCreated()->json();
    $this->deleteJson('/api/v1/designs/'.$created['id'], [], studioApiHeaders($this->key))->assertOk();
    $delete = '/api/v1/design-folders/'.$folder['id'];
    $this->deleteJson($delete, [], studioApiHeaders($this->mcpKey(User::factory()->create())))->assertNotFound();
    $this->deleteJson($delete, [], studioApiHeaders($this->key))->assertOk();
    $this->postJson('/api/v1/designs/'.$created['id'].'/restore', [], studioApiHeaders($this->key))->assertOk()->assertJsonPath('folder_id', null)->assertJsonPath('revision', 1);
});

test('Studio MCP: folder management checks brand ownership and removes associations without deleting designs', function () {
    [$error, $folder] = $this->callTool($this->key, 'manage_design_folder', ['action' => 'create', 'brand_id' => $this->brand->uuid, 'name' => 'MCP']);
    expect($error)->toBeFalse();
    [$listError, $list] = $this->callTool($this->mcpKey($this->user, ['designs:read']), 'manage_design_folder', ['action' => 'list', 'brand_id' => $this->brand->uuid]);
    expect($listError)->toBeFalse()->and($list['folders'][0]['id'])->toBe($folder['id']);
    [, $design] = $this->callTool($this->key, 'create_design', ['brand_id' => $this->brand->uuid, 'name' => 'Con carpeta', 'document' => StudioDocument::blank(), 'folder_id' => $folder['id']]);
    $otherBrand = Brand::factory()->for($this->user)->create();
    [$wrongBrand] = $this->callTool($this->key, 'manage_design_folder', ['action' => 'delete', 'brand_id' => $otherBrand->uuid, 'folder_id' => $folder['id']]);
    [$wrongUser] = $this->callTool($this->mcpKey(User::factory()->create()), 'manage_design_folder', ['action' => 'delete', 'brand_id' => $this->brand->uuid, 'folder_id' => $folder['id']]);
    [$readOnly] = $this->callTool($this->mcpKey($this->user, ['designs:read']), 'manage_design_folder', ['action' => 'delete', 'brand_id' => $this->brand->uuid, 'folder_id' => $folder['id']]);
    expect($wrongBrand)->toBeTrue()->and($wrongUser)->toBeTrue()->and($readOnly)->toBeTrue();
    [$deleted, $result] = $this->callTool($this->key, 'manage_design_folder', ['action' => 'delete', 'brand_id' => $this->brand->uuid, 'folder_id' => $folder['id']]);
    expect($deleted)->toBeFalse()->and($result['deleted'])->toBeTrue();
    [, $read] = $this->callTool($this->key, 'get_design', ['design_id' => $design['id']]);
    expect($read['folder_id'])->toBeNull()->and($read['revision'])->toBe(1);
});

test('Studio API contract: nullable properties emitted by real responses agree with OpenAPI', function () {
    Queue::fake();
    $export = $this->postJson('/api/v1/designs/'.$this->design->uuid.'/exports', ['revision' => 1, 'format' => 'png', 'pages' => ['page_1']], studioApiHeaders($this->key))->assertAccepted()->json();
    $kit = $this->putJson('/api/v1/brands/'.$this->brand->uuid.'/brand-kit', ['guidelines' => null, 'voice' => null], studioApiHeaders($this->key))->assertOk()->json();
    $design = $this->getJson('/api/v1/designs/'.$this->design->uuid, studioApiHeaders($this->key))->assertOk()->json();
    $schemas = Yaml::parseFile(base_path('docs/api/openapi.yaml'))['components']['schemas'];
    foreach ([['Export', $export, ['media_ids', 'error', 'download_url']], ['BrandKit', $kit, ['guidelines', 'voice']], ['CreateDesign', $design, ['folder_id']]] as [$component, $response, $fields]) {
        foreach ($fields as $field) {
            expect($response)->toHaveKey($field);
            $property = $schemas[$component]['properties'][$field];
            if ($response[$field] === null) {
                expect($property['nullable'] ?? false)->toBeTrue($component.'.'.$field.' rechaza un null de la API');
            } else {
                $type = match (true) {
                    is_int($response[$field]) => 'integer', is_array($response[$field]) => 'array', default => 'string'
                };
                expect($property['type'])->toBe($type);
            }
        }
    }
});

test('Studio API and MCP: export history is bounded and pages do not duplicate ids', function () {
    for ($i = 0; $i < 55; $i++) {
        DesignExport::create(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'design_id' => $this->design->id,
            'revision' => 1, 'format' => 'png', 'pages' => ['page_1'], 'status' => 'pending']);
    }
    $url = '/api/v1/designs/'.$this->design->uuid;
    $first = $this->getJson($url, studioApiHeaders($this->key))->assertOk()->assertJsonCount(50, 'exports')->assertJsonPath('exports_pagination.total', 55)->json('exports');
    $second = $this->getJson($url.'/exports?page=2', studioApiHeaders($this->key))->assertOk()->assertJsonCount(5, 'exports')->assertJsonPath('pagination.current_page', 2)->json('exports');
    expect(array_intersect(array_column($first, 'id'), array_column($second, 'id')))->toBe([]);
    [, $mcpFirst] = $this->callTool($this->key, 'get_design', ['design_id' => $this->design->uuid]);
    [, $mcpSecond] = $this->callTool($this->key, 'get_design', ['design_id' => $this->design->uuid, 'exports_page' => 2]);
    expect($mcpFirst['exports'])->toHaveCount(50)->and($mcpSecond['exports'])->toHaveCount(5)->and($mcpSecond['exports_pagination']['current_page'])->toBe(2)
        ->and(array_intersect(array_column($mcpFirst['exports'], 'id'), array_column($mcpSecond['exports'], 'id')))->toBe([]);
    $this->getJson($url.'/exports?per_page=101', studioApiHeaders($this->key))->assertUnprocessable();
});

test('Studio MCP: list_designs pages with the common cursor contract', function () {
    for ($i = 0; $i < 25; $i++) {
        app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Paginado '.$i, 'document' => StudioDocument::blank()]);
    }
    [$error, $first] = $this->callTool($this->key, 'list_designs', ['brand_id' => $this->brand->uuid]);
    expect($error)->toBeFalse()->and($first['designs'])->toHaveCount(24)->and($first['has_more'])->toBeTrue()->and($first['next_cursor'])->toBeString();
    [$secondError, $second] = $this->callTool($this->key, 'list_designs', ['brand_id' => $this->brand->uuid, 'cursor' => $first['next_cursor']]);
    expect($secondError)->toBeFalse()->and($second['designs'])->toHaveCount(2)->and($second['has_more'])->toBeFalse()->and($second['next_cursor'])->toBeNull()
        ->and(array_intersect(array_column($first['designs'], 'id'), array_column($second['designs'], 'id')))->toBe([]);
    [$bad] = $this->callTool($this->key, 'list_designs', ['brand_id' => $this->brand->uuid, 'cursor' => 'no-es-un-cursor']);
    expect($bad)->toBeTrue();
});

test('Studio MCP: own ready media can be registered for a native image design end to end', function () {
    $asset = MediaAsset::factory()->for($this->user)->create(['mime' => 'image/png']);
    [$error, $attached] = $this->callTool($this->key, 'attach_design_asset', ['brand_id' => $this->brand->uuid, 'media_id' => $asset->uuid]);
    expect($error)->toBeFalse()->and($attached['id'])->toBe($asset->uuid);
    $document = StudioDocument::blank();
    $document['pages'][0]['elements'] = [['id' => 'image', 'type' => 'image', 'x' => 0, 'y' => 0, 'width' => 1080, 'height' => 1080, 'asset_id' => $asset->uuid]];
    [$createdError, $design] = $this->callTool($this->key, 'create_design', ['brand_id' => $this->brand->uuid, 'name' => 'Imagen MCP', 'document' => $document]);
    expect($createdError)->toBeFalse()->and($design['document'])->toBe($document);
    [$foreignError] = $this->callTool($this->key, 'attach_design_asset', ['brand_id' => $this->brand->uuid, 'media_id' => MediaAsset::factory()->create()->id]);
    expect($foreignError)->toBeTrue();
});

test('Studio API and MCP: renderer requests return genuine pending jobs and never invented media', function () {
    Queue::fake();
    $payload = ['revision' => 1, 'format' => 'png', 'pages' => ['page_1']];
    $export = $this->postJson('/api/v1/designs/'.$this->design->uuid.'/exports', $payload, studioApiHeaders($this->key))
        ->assertAccepted()->assertJsonPath('status', 'pending')->json();
    expect($export['media_ids'])->toBeNull();
    $this->getJson('/api/v1/design-exports/'.$export['id'], studioApiHeaders($this->key))->assertOk()->assertJsonPath('status', 'pending');
    [$error, $mcpExport] = $this->callTool($this->key, 'export_design', ['design_id' => $this->design->uuid] + $payload);
    expect($error)->toBeFalse()->and($mcpExport['status'])->toBe('pending')->and($mcpExport['media_ids'])->toBeNull();
    Queue::assertPushed(RenderStudioDesign::class, 2);
    $this->postJson('/api/v1/designs/'.$this->design->uuid.'/exports', ['revision' => 999, 'format' => 'png', 'pages' => ['page_1']], studioApiHeaders($this->key))->assertUnprocessable();
});

test('Studio API: private asset bytes require bearer read scope with no session fallback', function () {
    Storage::fake('local');
    $asset = MediaAsset::factory()->for($this->user)->create(['mime' => 'image/png']);
    Storage::disk('local')->put($asset->path, 'private-bytes');
    $url = $this->postJson('/api/v1/brands/'.$this->brand->uuid.'/design-assets', ['media_id' => $asset->uuid], studioApiHeaders($this->key))->assertCreated()->json('asset.file_url');
    $this->get($url, studioApiHeaders($this->key))->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->getJson($url, studioApiHeaders($this->mcpKey(User::factory()->create())))->assertNotFound();
    app('auth')->forgetGuards(); // sin el usuario que la petición anterior dejó resuelto en el guard de la API
    $this->withHeader('Authorization', '')->actingAs($this->user)->getJson($url)->assertUnauthorized();
});

test('Studio MCP: create update read and kit use explicit token ownership and abilities', function () {
    [$error, $created] = $this->callTool($this->key, 'create_design', ['brand_id' => $this->brand->uuid, 'name' => 'Desde MCP', 'document' => StudioDocument::blank()]);
    expect($error)->toBeFalse()->and($created['revision'])->toBe(1);
    [, $updated] = $this->callTool($this->key, 'update_design', ['design_id' => $created['id'], 'name' => 'Guardado', 'revision' => 1, 'document' => StudioDocument::blank()]);
    expect($updated['revision'])->toBe(2);
    [$stale, $message] = $this->callTool($this->key, 'update_design', ['design_id' => $created['id'], 'name' => 'Viejo', 'revision' => 1, 'document' => StudioDocument::blank()]);
    expect($stale)->toBeTrue()->and($message)->toContain('409');
    [$denied] = $this->callTool($this->mcpKey($this->user, ['designs:read']), 'create_design', ['brand_id' => $this->brand->uuid, 'name' => 'No', 'document' => StudioDocument::blank()]);
    expect($denied)->toBeTrue();
    [$foreign] = $this->callTool($this->mcpKey(User::factory()->create()), 'get_design', ['design_id' => $created['id']]);
    expect($foreign)->toBeTrue();
    [$kitError, $kit] = $this->callTool($this->key, 'manage_brand_kit', ['brand_id' => $this->brand->uuid, 'kit' => ['voice' => 'Clara']]);
    expect($kitError)->toBeFalse()->and($kit['voice'])->toBe('Clara');
});

test('la biblioteca abre sin kit ni assets completos', function () {
    $this->actingAs($this->user)->getJson(route('studio.designs.index', $this->brand))
        ->assertOk()->assertJsonMissingPath('kit')->assertJsonMissingPath('assets')->assertJsonMissingPath('templateKit')->assertJsonStructure(['fonts']);
});

test('dos referencias entre mil recursos en editor API y MCP', function () {
    $media = MediaAsset::factory()->for($this->user)->count(1000)->create();
    foreach ($media->chunk(100) as $chunk) {
        DB::table('studio_assets')->insert($chunk->map(fn ($asset) => ['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'media_asset_id' => $asset->id])->values()->all());
    }
    $ids = [$media->first()->uuid, $media->last()->uuid];
    $document = $this->design->document;
    $media->last()->update(['kind' => 'audio', 'mime' => 'audio/wav', 'duration' => 12, 'audio_codec' => 'pcm_s16le']);
    $document['schema_version'] = 2;
    $document['pages'][0]['elements'][] = ['id' => 'foto', 'type' => 'image', 'asset_id' => $ids[0], 'x' => 0, 'y' => 0, 'width' => 100, 'height' => 100];
    $document['timeline'] = ['fps' => 30, 'audio_tracks' => [['id' => 'musica', 'asset_id' => $ids[1], 'start' => 0, 'duration' => 3]]];
    app(StudioService::class)->update($this->user, $this->design, ['name' => 'Foto con música', 'document' => $document, 'revision' => 1]);
    [$error, $data] = $this->callTool($this->key, 'get_design', ['design_id' => $this->design->uuid]);
    expect($error)->toBeFalse()->and(array_column($data['assets'], 'id'))->toEqualCanonicalizing($ids);
    [$error, $firstPage] = $this->callTool($this->key, 'get_design', ['design_id' => $this->design->uuid, 'view' => 'resources']);
    expect($error)->toBeFalse()->and($firstPage['media'])->toHaveCount(50)->and($firstPage['has_more'])->toBeTrue();
    [$error, $secondPage] = $this->callTool($this->key, 'get_design', ['design_id' => $this->design->uuid, 'view' => 'resources', 'cursor' => $firstPage['next_cursor']]);
    expect($error)->toBeFalse()->and($secondPage['media'][0]['id'])->toBe($media[949]->uuid);
    $this->getJson('/api/v1/designs/'.$this->design->uuid, studioApiHeaders($this->key))->assertOk()->assertJsonCount(2, 'assets');
    $this->actingAs($this->user)->get(route('studio.designs.edit', $this->design))
        ->assertInertia(fn ($page) => $page->has('assets', 2)->where('assets', fn ($assets) => collect($assets)->pluck('id')->sort()->values()->all() === collect($ids)->sort()->values()->all()));
    $first = $this->getJson(route('brands.resources.index', [$this->brand, 'scope' => 'studio']))->assertOk()->assertJsonCount(50, 'media')->json();
    $this->getJson(route('brands.resources.index', [$this->brand, 'scope' => 'studio', 'cursor' => $first['next_cursor']]))
        ->assertOk()->assertJsonPath('media.0.id', $media[949]->uuid);
});

test('una referencia histórica indisponible conserva el diseño en web API y MCP', function () {
    $asset = MediaAsset::factory()->for($this->user)->create();
    $design = app(StudioService::class)->createFromImage($this->user, $this->brand, $asset->id);
    DB::table('studio_assets')->where('media_asset_id', $asset->id)->delete();
    Log::spy();
    [$failed, $data] = $this->callTool($this->key, 'get_design', ['design_id' => $design->uuid]);
    expect($failed)->toBeFalse()->and($data['assets'][0])->toBe(['id' => $asset->uuid, 'unavailable' => true]);
    $this->getJson('/api/v1/designs/'.$design->uuid, studioApiHeaders($this->key))->assertOk()->assertJsonPath('assets.0.unavailable', true);
    $this->actingAs($this->user)->get(route('studio.designs.edit', $design))->assertInertia(fn ($page) => $page->where('assets.0.unavailable', true));
    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => ($context['design_id'] ?? null) === $design->uuid)->atLeast()->once();
});
