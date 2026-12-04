<?php

use App\Jobs\Studio\DeleteStudioFontFile;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\StudioFont;
use App\Models\User;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioFonts;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\McpClient;

uses(McpClient::class);

beforeEach(function () {
    Storage::fake('local');
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->otherBrand = Brand::factory()->for($this->user)->create();
    $this->actingAs($this->user);
    $this->fontsUrl = '/brands/'.$this->brand->uuid.'/studio/fonts';
});

test('Studio fonts: the private brand catalog is paginated and starts empty', function () {
    $this->getJson($this->fontsUrl.'?per_page=5')->assertOk()
        ->assertJsonPath('fonts', [])->assertJsonPath('pagination.total', 0)
        ->assertJsonPath('pagination.per_page', 5)->assertJsonPath('pagination.next_page', null);
});

test('Studio fonts: rejects corrupt font bytes without registering or storing a resource', function () {
    $response = $this->post($this->fontsUrl, ['file' => UploadedFile::fake()->createWithContent('pretend.ttf', 'not an actual font')], ['Accept' => 'application/json']);
    $response->assertUnprocessable()->assertJsonValidationErrors('file');
    expect(Storage::disk('local')->allFiles('studio-fonts'))->toBe([]);
});

function studioFontUpload(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('SpaceGrotesk.ttf', file_get_contents(base_path('tests/Fixtures/fonts/SpaceGrotesk-Variable.ttf')));
}

test('Studio fonts: uploads a real licensed font and serves normalized WOFF2 bytes privately', function () {
    $response = $this->post($this->fontsUrl, ['file' => studioFontUpload(), 'name' => 'Nuestra tipografía'], ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('font.family', 'Space Grotesk')->assertJsonPath('font.format', 'woff2')
        ->assertJsonPath('font.mime', 'font/woff2')->assertJsonPath('font.status', 'ready')->assertJsonPath('font.name', 'Nuestra tipografía');
    $font = $response->json('font');
    expect($font['css_family'])->toBe('StudioFont_'.str_replace('-', '', $font['id']).'_'.substr($font['sha256'], 0, 16))
        ->and($font)->not->toHaveKeys(['path', 'disk', 'user_id']);
    $file = $this->get($font['file_url'])->assertOk()->assertHeader('Content-Type', 'font/woff2')->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    $bytes = $file->streamedContent();
    expect(substr($bytes, 0, 4))->toBe('wOF2')->and(hash('sha256', $bytes))->toBe($font['sha256'])->and(strlen($bytes))->toBe($font['size']);
});

function uploadedStudioFont($test): array
{
    return $test->post($test->fontsUrl, ['file' => studioFontUpload()], ['Accept' => 'application/json'])->assertCreated()->json('font');
}

test('Studio fonts: deletion waits for the outer transaction and preserves bytes on rollback', function (bool $commit) {
    $font = uploadedStudioFont($this);
    $row = StudioFont::query()->where('uuid', $font['id'])->firstOrFail();
    $disk = Storage::disk($row->disk);

    DB::beginTransaction();
    try {
        app(StudioFonts::class)->delete($this->user, $this->brand, $row->id);
        $this->assertModelMissing($row);
        $disk->assertExists($row->path);
    } finally {
        $commit ? DB::commit() : DB::rollBack();
    }

    if ($commit) {
        $disk->assertMissing($row->path);
    } else {
        $this->assertModelExists($row);
        $disk->assertExists($row->path);
    }
})->with(['commit' => true, 'rollback' => false]);

test('Studio fonts: storage failure after commit queues cleanup and the delete stays successful', function (bool $throws) {
    Queue::fake();
    $font = uploadedStudioFont($this);
    $row = StudioFont::query()->where('uuid', $font['id'])->firstOrFail();
    $disk = Storage::disk($row->disk);
    $unavailable = Mockery::mock($disk);
    $delete = $unavailable->shouldReceive('delete')->once()->with($row->path);
    $throws ? $delete->andThrow(new RuntimeException('Storage unavailable')) : $delete->andReturnFalse();
    Storage::set($row->disk, $unavailable);

    $this->deleteJson($this->fontsUrl.'/'.$row->uuid)->assertNoContent();
    $this->assertModelMissing($row);
    $disk->assertExists($row->path);
    Queue::assertPushedOn('media', DeleteStudioFontFile::class, fn ($job) => $job->disk === $row->disk && $job->path === $row->path);
    Storage::set($row->disk, $disk);
    (new DeleteStudioFontFile($row->disk, $row->path))->handle();
    $disk->assertMissing($row->path);
})->with(['throws' => true, 'returns false' => false]);

test('Studio fonts: deleting a brand or owner cascades font references without blocking unrelated brands', function (string $target) {
    $font = uploadedStudioFont($this);
    $fontId = studioFontId($font);
    $document = studioFontScene($font['id'], $font['family']);
    $this->postJson('/brands/'.$this->brand->uuid.'/studio/designs', ['name' => 'Con fuente', 'document' => $document])->assertCreated();
    $this->putJson('/brands/'.$this->brand->uuid.'/studio/brand-kit', ['fonts' => [$font['family']], 'font_ids' => [$font['id']]])->assertOk();
    $unrelated = Brand::factory()->for(User::factory()->create())->create();
    expect(DB::table('studio_font_usages')->where('font_id', studioFontId($font))->exists())->toBeTrue();
    ($target === 'brand' ? $this->brand : $this->user)->delete();
    expect(StudioFont::withoutUserScope()->where('uuid', $font['id'])->first())->toBeNull()
        ->and(Brand::withoutUserScope()->find($unrelated->id))->not->toBeNull()
        ->and(DB::table('studio_font_usages')->where('font_id', $fontId)->exists())->toBeFalse()
        ->and(DB::table('studio_brand_kit_fonts')->where('font_id', $fontId)->exists())->toBeFalse();
})->with(['brand', 'user']);

function studioFontId(array $font): int
{
    return StudioFont::withoutUserScope()->where('uuid', $font['id'])->value('id');
}

function studioFontScene(?string $fontId = null, string $family = 'Arial'): array
{
    $document = StudioDocument::blank();
    $element = ['id' => 'title', 'type' => 'text', 'x' => 10, 'y' => 10, 'width' => 600, 'height' => 80, 'text' => 'Texto de marca', 'fontFamily' => $family, 'fontSize' => 48];
    if ($fontId !== null) {
        $element['font_id'] = $fontId;
    }
    $document['pages'][0]['elements'] = [$element];

    return $document;
}

test('Studio fonts: private font references survive saving and are isolated by brand', function () {
    $font = uploadedStudioFont($this);
    $document = studioFontScene($font['id'], $font['family']);
    $created = $this->postJson('/brands/'.$this->brand->uuid.'/studio/designs', ['name' => 'Fuente propia', 'document' => $document])->assertCreated();
    $this->getJson('/studio/designs/'.$created->json('design.id'))->assertOk()->assertJsonPath('design.document', $document);
    $this->postJson('/brands/'.$this->otherBrand->uuid.'/studio/designs', ['name' => 'Ajena a marca', 'document' => $document])->assertUnprocessable();
    $this->get('/brands/'.$this->otherBrand->uuid.'/studio/fonts/'.$font['id'].'/file')->assertNotFound();
});

test('Studio fonts: archived fonts remain usable by history and deletion protects every revision', function () {
    $font = uploadedStudioFont($this);
    $document = studioFontScene($font['id'], $font['family']);
    $created = $this->postJson('/brands/'.$this->brand->uuid.'/studio/designs', ['name' => 'Con historial', 'document' => $document])->assertCreated()->json('design');
    $this->patchJson('/studio/designs/'.$created['id'], ['name' => 'Ahora local', 'revision' => 1, 'document' => studioFontScene()])->assertOk();
    $url = $this->fontsUrl.'/'.$font['id'];
    $this->deleteJson($url)->assertConflict();
    $this->postJson($url.'/archive')->assertOk()->assertJsonPath('font.archived_at', fn ($value) => is_string($value));
    $this->getJson($this->fontsUrl)->assertOk()->assertJsonCount(0, 'fonts');
    $this->getJson($this->fontsUrl.'?archived=true')->assertOk()->assertJsonPath('fonts.0.id', $font['id']);
    $this->get($font['file_url'])->assertOk();
    $this->postJson('/brands/'.$this->brand->uuid.'/studio/designs', ['name' => 'Copia histórica', 'document' => $document])->assertCreated();
    $this->postJson($url.'/restore')->assertOk()->assertJsonPath('font.archived_at', null);
});

test('Studio fonts: a reserved internal font family cannot bypass a private font reference', function () {
    $this->postJson('/brands/'.$this->brand->uuid.'/studio/designs', ['name' => 'No eludir', 'document' => studioFontScene(null, 'StudioFont_999_abcd')])->assertUnprocessable();
});

test('Studio images: a typed mask is stored while a crop outside natural pixels is rejected', function () {
    $asset = MediaAsset::factory()->for($this->user)->create(['width' => 200, 'height' => 100]);
    $this->postJson('/brands/'.$this->brand->uuid.'/studio/assets', ['media_id' => $asset->uuid])->assertCreated();
    $document = StudioDocument::blank();
    $document['pages'][0]['elements'] = [['id' => 'photo', 'type' => 'image', 'asset_id' => $asset->uuid, 'x' => 0, 'y' => 0,
        'width' => 100, 'height' => 100, 'cropX' => 10, 'mask' => ['type' => 'ellipse']]];
    $this->postJson('/brands/'.$this->brand->uuid.'/studio/designs', ['name' => 'Máscara', 'document' => $document])->assertCreated()->assertJsonPath('design.document', $document);
    unset($document['pages'][0]['elements'][0]['mask']);
    $document['pages'][0]['elements'][0]['cropX'] = 200;
    $this->postJson('/brands/'.$this->brand->uuid.'/studio/designs', ['name' => 'Fuera', 'document' => $document])->assertUnprocessable();
});

test('Studio images: crop origin cannot point outside the natural resource', function () {
    $asset = MediaAsset::factory()->for($this->user)->create(['width' => 200, 'height' => 100]);
    $this->postJson('/brands/'.$this->brand->uuid.'/studio/assets', ['media_id' => $asset->uuid])->assertCreated();
    $document = StudioDocument::blank();
    $document['pages'][0]['elements'] = [['id' => 'photo', 'type' => 'image', 'asset_id' => $asset->uuid, 'x' => 0, 'y' => 0, 'width' => 100, 'height' => 100, 'cropX' => 200]];
    $this->postJson('/brands/'.$this->brand->uuid.'/studio/designs', ['name' => 'Fuera', 'document' => $document])->assertUnprocessable();
});

test('Studio fonts: applying a kit resolves bold text by family and weight instead of pinning the kit face', function () {
    $first = uploadedStudioFont($this);
    $second = uploadedStudioFont($this);
    $heavy = StudioFont::where('uuid', $second['id'])->firstOrFail()->replicate()->fill(['weight' => 700]);
    $heavy->save();
    $kitUrl = '/brands/'.$this->brand->uuid.'/studio/brand-kit';
    $this->putJson($kitUrl, ['fonts' => [$first['family']], 'font_ids' => [$first['id']]])->assertOk()->assertJsonPath('kit.font_ids.0', $first['id']);
    $document = studioFontScene($first['id'], $first['family']);
    $document['pages'][0]['elements'][0]['fontWeight'] = 700;
    $created = $this->postJson('/brands/'.$this->brand->uuid.'/studio/designs', ['name' => 'Kit trazable', 'document' => $document])->assertCreated()->json('design');
    $this->putJson($kitUrl, ['fonts' => [$second['family']], 'font_ids' => [$second['id']]])->assertOk();
    $updated = $this->postJson('/studio/designs/'.$created['id'].'/apply-kit', ['revision' => 1])->assertOk()
        ->assertJsonMissingPath('design.document.pages.0.elements.0.font_id')
        ->assertJsonPath('design.document.pages.0.elements.0.fontFamily', $second['family'])
        ->assertJsonPath('design.document.pages.0.elements.0.fontWeight', 700)->json('design.document');
    expect(app(StudioFonts::class)->resolvedIdsFromDocument($this->user->id, $this->brand->id, $updated))->toBe([$heavy->uuid]);
});

test('Studio fonts: a revision records implicitly resolved files and prevents their deletion', function () {
    $font = uploadedStudioFont($this);
    $document = studioFontScene(null, $font['family']);
    $document['pages'][0]['elements'][0]['fontWeight'] = $font['weight'];
    $this->postJson('/brands/'.$this->brand->uuid.'/studio/designs', ['name' => 'Fuente implícita', 'document' => $document])->assertCreated();

    expect(DB::table('studio_font_usages')->where('font_id', studioFontId($font))->exists())->toBeTrue();
    $this->deleteJson($this->fontsUrl.'/'.$font['id'])->assertStatus(409);
});

test('Studio fonts: a face added later blocks deletion only if history resolves to it', function (int $weight, int $status) {
    $document = studioFontScene(null, 'Space Grotesk');
    $document['pages'][0]['elements'][0]['fontWeight'] = 700;
    $this->postJson('/brands/'.$this->brand->uuid.'/studio/designs', ['name' => 'Fuente posterior', 'document' => $document])->assertCreated();
    $font = uploadedStudioFont($this);
    StudioFont::where('uuid', $font['id'])->firstOrFail()->update(['weight' => $weight]);

    $this->deleteJson($this->fontsUrl.'/'.$font['id'])->assertStatus($status);
})->with([
    'exact private weight' => [700, 409],
    'requested weight covered by library' => [800, 204],
]);

test('Studio fonts: API requires abilities and returns bearer-readable font resources', function () {
    $font = uploadedStudioFont($this);
    app('auth')->forgetGuards();
    $apiUrl = '/api/v1/brands/'.$this->brand->uuid.'/design-fonts';
    $this->getJson($apiUrl)->assertUnauthorized();
    $reader = $this->mcpKey($this->user, ['designs:read']);
    $this->getJson($apiUrl, ['Authorization' => 'Bearer '.$reader])->assertOk()->assertJsonPath('fonts.0.id', $font['id']);
    $data = $this->getJson($apiUrl.'/'.$font['id'], ['Authorization' => 'Bearer '.$reader])->assertOk()->json('font');
    expect($data['file_url'])->toStartWith('/api/v1/');
    $this->get($data['file_url'], ['Authorization' => 'Bearer '.$reader])->assertOk();
    $this->post($apiUrl, ['file' => studioFontUpload()], ['Authorization' => 'Bearer '.$reader, 'Accept' => 'application/json'])->assertForbidden();
    $writer = $this->mcpKey($this->user, ['designs:write']);
    app('auth')->forgetGuards();
    $this->post($apiUrl, ['file' => studioFontUpload()], ['Authorization' => 'Bearer '.$writer, 'Accept' => 'application/json'])->assertCreated();
});

test('Studio fonts: MCP discovers and lists private fonts with exact read and write abilities', function () {
    $font = uploadedStudioFont($this);
    [$error, $data] = $this->callTool($this->mcpKey($this->user, ['designs:read']), 'manage_studio_font', ['action' => 'list', 'brand_id' => $this->brand->uuid]);
    expect($error)->toBeFalse()->and($data['fonts'][0]['id'])->toBe($font['id']);
    [$denied] = $this->callTool($this->mcpKey($this->user, ['designs:read']), 'manage_studio_font', ['action' => 'upload', 'brand_id' => $this->brand->uuid,
        'name' => 'No escribir', 'file_base64' => base64_encode(file_get_contents(base_path('tests/Fixtures/fonts/SpaceGrotesk-Variable.ttf')))]);
    expect($denied)->toBeTrue();
});

test('Studio fonts: unavailable parser returns an explicit retryable error and cleans probe bytes', function () {
    $pattern = sys_get_temp_dir().DIRECTORY_SEPARATOR.'studio-font-*';
    $before = glob($pattern);
    config(['studio.python' => base_path('missing-python-executable')]);
    $this->post($this->fontsUrl, ['file' => studioFontUpload()], ['Accept' => 'application/json'])->assertStatus(503);
    expect(glob($pattern))->toBe($before);
});

test('Studio fonts: MCP removes the actual probe input and output after a parser failure', function () {
    $paths = [];
    Process::fake(function ($process) use (&$paths) {
        $paths = array_slice($process->command, 3, 2);
        expect($paths)->toHaveCount(2)
            ->and(is_file($paths[0]))->toBeTrue()
            ->and(is_file($paths[1]))->toBeTrue();

        return Process::result(output: '{"error":"runtime_unavailable"}', exitCode: 2);
    });
    $writer = $this->mcpKey($this->user, ['designs:write']);
    [$error, $data] = $this->callTool($writer, 'manage_studio_font', [
        'action' => 'upload', 'brand_id' => $this->brand->uuid,
        'file_base64' => base64_encode(file_get_contents(base_path('tests/Fixtures/fonts/SpaceGrotesk-Variable.ttf'))),
    ]);

    expect($error)->toBeTrue()->and($data)->toContain('No se pudo completar la operación')
        ->and($paths)->toHaveCount(2)
        ->and(is_file($paths[0]))->toBeFalse()
        ->and(is_file($paths[1]))->toBeFalse()
        ->and(dirname($paths[1]))->toBe(sys_get_temp_dir())
        ->and(basename($paths[1]))->toStartWith('studio-font-');
});

test('Studio fonts preserve a storage failure when deleting the failed write also throws', function () {
    Exceptions::fake();
    $original = new RuntimeException('Falló el guardado de la fuente.');
    $cleanup = new RuntimeException('Falló la limpieza de la fuente.');
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('put')->once()->andThrow($original);
    $disk->shouldReceive('delete')->once()->andThrow($cleanup);
    Storage::set('local', $disk);
    config(['studio.fonts.disk' => 'local']);

    expect(fn () => app(StudioFonts::class)->upload($this->user, $this->brand, studioFontUpload()))
        ->toThrow(RuntimeException::class, $original->getMessage());
    Exceptions::assertReported(fn (RuntimeException $exception) => $exception === $cleanup);
});

test('Studio fonts: source WOFF2, literal search, kit retention and deletion use real bytes', function () {
    $file = UploadedFile::fake()->createWithContent('source.woff2', file_get_contents(base_path('tests/Fixtures/fonts/SpaceGrotesk-Variable.woff2')));
    $font = $this->post($this->fontsUrl, ['file' => $file, 'name' => '100%_brand'], ['Accept' => 'application/json'])->assertCreated()->json('font');
    $this->getJson($this->fontsUrl.'?query='.urlencode('%_'))->assertOk()->assertJsonCount(1, 'fonts');
    $this->getJson($this->fontsUrl.'?query=nonexistent')->assertJsonCount(0, 'fonts');
    $kit = '/brands/'.$this->brand->uuid.'/studio/brand-kit';
    $this->putJson($kit, ['fonts' => [$font['family']], 'font_ids' => [$font['id']]])->assertOk();
    $this->deleteJson($this->fontsUrl.'/'.$font['id'])->assertStatus(409);
    $this->putJson($kit, ['fonts' => ['Arial']])->assertOk()->assertJsonPath('kit.font_ids.0', null);
    $this->deleteJson($this->fontsUrl.'/'.$font['id'])->assertNoContent();
    $this->get($font['file_url'])->assertNotFound();
});

test('Studio fonts: kits reject misaligned, foreign and mismatched font resources', function () {
    $font = uploadedStudioFont($this);
    $kit = '/brands/'.$this->brand->uuid.'/studio/brand-kit';
    $this->putJson($kit, ['fonts' => [$font['family']], 'font_ids' => []])->assertUnprocessable();
    $this->putJson($kit, ['fonts' => ['Arial'], 'font_ids' => [$font['id']]])->assertUnprocessable();
    $this->putJson('/brands/'.$this->otherBrand->uuid.'/studio/brand-kit', ['fonts' => [$font['family']], 'font_ids' => [$font['id']]])->assertUnprocessable();
});

test('Studio fonts: index and mutations carry archived kit font metadata beyond the active catalog', function () {
    $font = uploadedStudioFont($this);
    $this->putJson('/brands/'.$this->brand->uuid.'/studio/brand-kit', ['fonts' => [$font['family']], 'font_ids' => [$font['id']]])->assertOk();
    $this->postJson($this->fontsUrl.'/'.$font['id'].'/archive')->assertOk();
    $this->getJson('/brands/'.$this->brand->uuid.'/studio/designs')->assertOk()->assertJsonPath('fonts.0.id', $font['id']);
    $design = $this->postJson('/brands/'.$this->brand->uuid.'/studio/designs', ['name' => 'Metadata', 'document' => studioFontScene($font['id'], $font['family'])])->assertCreated()->json('design');
    expect($design['fonts'][0]['id'])->toBe($font['id']);
    $this->getJson('/studio/designs/'.$design['id'])->assertOk()->assertJsonPath('fonts.0.id', $font['id']);
});

test('Studio fonts: fallback family lists cannot name reserved private CSS families', function () {
    $this->postJson('/brands/'.$this->brand->uuid.'/studio/designs', ['name' => 'Reserved fallback', 'document' => studioFontScene(null, 'Arial, StudioFont_999_abcd')])->assertUnprocessable();
});

test('Studio fonts: MCP uploads bounded real bytes and supports archive restore and unused deletion', function () {
    $key = $this->mcpKey($this->user, ['designs:write', 'designs:read']);
    [$error, $result] = $this->callTool($key, 'manage_studio_font', ['action' => 'upload', 'brand_id' => $this->brand->uuid,
        'name' => 'Agent font', 'file_base64' => base64_encode(file_get_contents(base_path('tests/Fixtures/fonts/SpaceGrotesk-Variable.ttf')))]);
    expect($error)->toBeFalse()->and($result['font']['family'])->toBe('Space Grotesk');
    $id = $result['font']['id'];
    [$error, $archived] = $this->callTool($key, 'manage_studio_font', ['action' => 'archive', 'brand_id' => $this->brand->uuid, 'font_id' => $id]);
    expect($error)->toBeFalse()->and($archived['font']['archived_at'])->not->toBeNull();
    [$error, $restored] = $this->callTool($key, 'manage_studio_font', ['action' => 'restore', 'brand_id' => $this->brand->uuid, 'font_id' => $id]);
    expect($error)->toBeFalse()->and($restored['font']['archived_at'])->toBeNull();
    [$error, $deleted] = $this->callTool($key, 'manage_studio_font', ['action' => 'delete', 'brand_id' => $this->brand->uuid, 'font_id' => $id]);
    expect($error)->toBeFalse()->and($deleted['deleted'])->toBeTrue();
    [$error] = $this->callTool($key, 'manage_studio_font', ['action' => 'upload', 'brand_id' => $this->brand->uuid, 'file_base64' => 'not base64!']);
    expect($error)->toBeTrue();
});
