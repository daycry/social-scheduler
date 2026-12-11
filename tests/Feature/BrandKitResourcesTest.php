<?php

use App\Mcp\Tools\DeleteMedia;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\Design;
use App\Models\Studio\DesignExport;
use App\Models\Studio\DesignRevision;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use App\Services\Studio\StudioAssets;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioEditor;
use App\Services\Studio\StudioRenderer;
use App\Services\Studio\StudioService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Support\McpClient;

uses(McpClient::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->key = $this->mcpKey($this->user, ['designs:read', 'designs:write', 'media:write']);
    $this->disk = Storage::fake('local');
    $this->resource = function (array $attributes = [], ?Brand $brand = null) {
        $media = MediaAsset::factory()->for($this->user)->create(['disk' => 'local'] + $attributes);
        $this->disk->put($media->path, 'contenido del recurso');

        return app(StudioAssets::class)->attach($this->user, $brand ?? $this->brand, $media->id);
    };
});

test('las tres entradas escriben los mismos UUID y ajustes de Recursos', function (string $channel) {
    $logo = ($this->resource)();
    $mark = ($this->resource)();
    $files = $this->disk->allFiles();
    $settings = ['logo_id' => $mark->uuid, 'enabled' => true, 'position' => 'center', 'opacity' => 80, 'size' => 15, 'margin' => 4];
    $payload = ['logos' => [$logo->uuid, $mark->uuid], 'watermark' => $settings];
    if ($channel === 'web') {
        $this->actingAs($this->user)->putJson(route('studio.kit.update', $this->brand), $payload)->assertOk();
    } elseif ($channel === 'api') {
        $this->withToken($this->key)->putJson(route('api.studio.kit.update', $this->brand), $payload)->assertOk();
    } else {
        [$error] = $this->callTool($this->key, 'manage_brand_kit', ['brand_id' => $this->brand->uuid, 'kit' => $payload]);
        expect($error)->toBeFalse();
    }
    [$error, $kit] = $this->callTool($this->key, 'manage_brand_kit', ['brand_id' => $this->brand->uuid]);
    expect($error)->toBeFalse()->and($kit['logos'])->toBe($payload['logos'])->and($kit['watermark'])->toEqual($settings);
    $this->withToken($this->key)->getJson(route('api.studio.kit.show', $this->brand))->assertOk()->assertJson($payload);
    $this->actingAs($this->user)->getJson(route('studio.kit.show', $this->brand))->assertOk()->assertJson(['kit' => $payload]);
    expect(MediaAsset::withoutUserScope()->count())->toBe(2)->and(StudioAsset::withoutUserScope()->count())->toBe(2)
        ->and($this->disk->allFiles())->toBe($files);
})->with(['web', 'api', 'mcp']);

test('el kit valida la marca el tipo y el límite de Recursos en las tres entradas', function (string $case) {
    $logos = match ($case) {
        'otra marca' => [($this->resource)([], Brand::factory()->for($this->user)->create())->uuid],
        'vídeo' => [($this->resource)(['kind' => 'video', 'mime' => 'video/mp4'])->uuid],
        'objeto' => ['portada' => ($this->resource)()->uuid],
        '31 logotipos' => array_map(fn () => ($this->resource)()->uuid, range(1, 31)),
    };
    $kit = ['logos' => $logos];
    [$error, $message] = $this->callTool($this->key, 'manage_brand_kit', ['brand_id' => $this->brand->uuid, 'kit' => $kit]);
    expect($error)->toBeTrue()->and($message)->toContain('logos');
    $this->withToken($this->key)->putJson(route('api.studio.kit.update', $this->brand), $kit)->assertUnprocessable()->assertJsonValidationErrors('logos');
    $this->actingAs($this->user)->putJson(route('studio.kit.update', $this->brand), $kit)->assertUnprocessable()->assertJsonValidationErrors('logos');
    expect(app(StudioService::class)->kit($this->user, $this->brand)['logos'])->toBe([]);
})->with(['otra marca', 'vídeo', 'objeto', '31 logotipos']);

test('una imagen válida como logotipo puede exceder los límites de la marca de agua', function () {
    $image = ($this->resource)(['size' => 9 * 1024 * 1024]);
    $logos = [$image->uuid];
    $kit = ['logos' => $logos, 'watermark' => ['logo_id' => $image->uuid]];
    $url = route('api.studio.kit.update', $this->brand);
    $this->withToken($this->key)->putJson($url, ['logos' => $logos])->assertOk()->assertJsonPath('logos', $logos);
    $this->putJson($url, $kit)->assertUnprocessable()->assertJsonValidationErrors('watermark.logo_id');
    [$error, $message] = $this->callTool($this->key, 'manage_brand_kit', ['brand_id' => $this->brand->uuid, 'kit' => $kit]);
    expect($error)->toBeTrue()->and($message)->toContain('watermark.logo_id');
    $this->actingAs($this->user)->putJson(route('studio.kit.update', $this->brand), $kit)->assertUnprocessable()->assertJsonValidationErrors('watermark.logo_id');
    expect(app(StudioService::class)->kit($this->user, $this->brand)['watermark']['logo_id'])->toBeNull();
});

test('el kit admite exactamente treinta imágenes y solo la marca propietaria puede cambiarlas', function () {
    $logos = array_map(fn () => ($this->resource)()->uuid, range(1, 30));
    $kit = ['logos' => $logos, 'watermark' => ['logo_id' => end($logos)]];
    $url = route('api.studio.kit.update', $this->brand);
    $foreign = User::factory()->create();
    $key = $this->mcpKey($foreign);
    $this->withToken($key)->putJson($url, $kit)->assertNotFound();
    [$denied] = $this->callTool($key, 'manage_brand_kit', ['brand_id' => $this->brand->uuid, 'kit' => $kit]);
    expect($denied)->toBeTrue();
    [$error, $saved] = $this->callTool($this->key, 'manage_brand_kit', ['brand_id' => $this->brand->uuid, 'kit' => $kit]);
    expect($error)->toBeFalse()->and($saved['logos'])->toBe($logos);
    $this->actingAs($foreign)->putJson(route('studio.kit.update', $this->brand), ['logos' => []])->assertNotFound();
});

test('el borrado explica el uso en Identidad y conserva el vínculo y el fichero hasta guardar la retirada', function (string $channel, bool $watermark) {
    $media = ($this->resource)();
    $studio = app(StudioService::class);
    $studio->updateKit($this->user, $this->brand, ['logos' => [$media->uuid], 'watermark' => ['logo_id' => $watermark ? $media->uuid : null]]);
    $message = $watermark
        ? "Esta imagen es el logotipo y la marca de agua de la marca «{$this->brand->name}» en Identidad. Quítala de Identidad antes de borrarla."
        : "Esta imagen es el logotipo de la marca «{$this->brand->name}» en Identidad. Quítala de Identidad antes de borrarla.";
    $delete = function (MediaAsset $asset, ?string $expected) use ($channel) {
        $context = ['brand_id' => $this->brand->uuid];
        if ($channel === 'mcp') {
            [$error, $result] = $this->callTool($this->key, 'delete_media', $context + ['media_id' => $asset->uuid]);
            expect($error)->toBe($expected !== null);
            if ($expected !== null) {
                expect($result)->toBe('409: '.$expected);
            } else {
                expect($result['deleted'])->toBeTrue();
            }
        } else {
            $response = $channel === 'api'
                ? $this->withToken($this->key)->deleteJson(route('api.media.destroy', [$asset] + $context))
                : $this->actingAs($this->user)->deleteJson(route('media.destroy', [$asset] + $context));
            $expected === null ? $response->assertOk() : $response->assertConflict()->assertJsonPath('message', $expected);
        }
    };
    $delete($media, $message);
    $this->disk->assertExists($media->path);
    $this->assertDatabaseHas('studio_assets', ['media_asset_id' => $media->id, 'brand_id' => $this->brand->id]);
    $free = ($this->resource)();
    $delete($free, null);
    $this->disk->assertMissing($free->path);
    $studio->updateKit($this->user, $this->brand, ['logos' => [], 'watermark' => ['enabled' => false, 'logo_id' => null]]);
    $delete($media, null);
    $this->disk->assertMissing($media->path);
    $this->assertDatabaseMissing('media_assets', ['uuid' => $media->uuid]);
})->with(['web', 'api', 'mcp'])->with([false, true]);

test('la biblioteca general también comunica el uso del kit antes del aviso de vínculo al Estudio', function () {
    $media = ($this->resource)();
    app(StudioService::class)->updateKit($this->user, $this->brand, ['logos' => [$media->uuid]]);
    $message = "Esta imagen es el logotipo de la marca «{$this->brand->name}» en Identidad. Quítala de Identidad antes de borrarla.";
    $this->withToken($this->key)->deleteJson(route('api.media.destroy', $media))->assertConflict()->assertJsonPath('message', $message);
    [$error, $result] = $this->callTool($this->key, 'delete_media', ['media_id' => $media->uuid]);
    expect($error)->toBeTrue()->and($result)->toBe('409: '.$message);
    $this->actingAs($this->user)->deleteJson(route('media.destroy', $media))->assertConflict()->assertJsonPath('message', $message);
    $this->disk->assertExists($media->path);
});

test('el borrado desde Recursos exige la marca correcta y acceso de escritura al Estudio', function () {
    $media = ($this->resource)();
    $other = Brand::factory()->for($this->user)->create();
    $mediaOnly = $this->mcpKey($this->user, ['media:write']);
    $url = fn (Brand $brand) => route('api.media.destroy', [$media, 'brand_id' => $brand->uuid]);
    $this->withToken($mediaOnly)->deleteJson($url($this->brand))->assertForbidden();
    app('auth')->forgetGuards();
    $this->withToken($this->key)->deleteJson($url($other))->assertNotFound();
    [$denied, $message] = $this->callTool($mediaOnly, 'delete_media', ['brand_id' => $this->brand->uuid, 'media_id' => $media->uuid]);
    expect($denied)->toBeTrue()->and($message)->toContain('designs:write');
    $this->disk->assertExists($media->path);
});

test('el borrado desde Recursos respeta otras marcas y diseños que usan el fichero', function () {
    $media = ($this->resource)();
    $other = Brand::factory()->for($this->user)->create();
    app(StudioAssets::class)->attach($this->user, $other, $media->id);
    $this->actingAs($this->user)->deleteJson(route('media.destroy', [$media, 'brand_id' => $this->brand->uuid]))->assertConflict()
        ->assertJsonPath('message', "Esta imagen está vinculada a Recursos de otra marca («{$other->name}»).");
    $image = ($this->resource)();
    app(StudioService::class)->createFromImage($this->user, $this->brand, $image->id);
    $this->deleteJson(route('media.destroy', [$image, 'brand_id' => $this->brand->uuid]))->assertConflict();
    expect(StudioAsset::withoutUserScope()->count())->toBe(3);
    $this->disk->assertExists([$media->path, $image->path]);
});

test('un diseño no guarda una referencia si el recurso desaparece después de validar el documento', function () {
    $image = ($this->resource)();
    $document = StudioDocument::blank();
    $document['pages'][0]['elements'][] = ['id' => 'foto', 'type' => 'image', 'asset_id' => $image->uuid,
        'x' => 0, 'y' => 0, 'width' => 50, 'height' => 50];
    Design::creating(fn () => StudioAsset::withoutUserScope()->where('media_asset_id', $image->id)->delete());

    expect(fn () => app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Edición simultánea', 'document' => $document]))
        ->toThrow(ValidationException::class, 'El recurso ha dejado de estar disponible en esta marca.');
    $this->assertDatabaseCount('studio_designs', 0);
});

test('el borrado desde Recursos respeta una transferencia de audio todavía pendiente', function () {
    $asset = MediaAsset::factory()->for($this->user)->create(['disk' => 'local', 'kind' => 'audio', 'mime' => 'audio/wav', 'status' => MediaAsset::STATUS_PENDING]);
    StudioAsset::withoutUserScope()->create(['brand_id' => $this->brand->id, 'user_id' => $this->user->id, 'media_asset_id' => $asset->id]);
    $this->disk->put($asset->path, 'transferencia');
    $this->actingAs($this->user)->deleteJson(route('media.destroy', [$asset, 'brand_id' => $this->brand->uuid]))->assertNotFound();
    $this->assertDatabaseHas('studio_assets', ['media_asset_id' => $asset->id]);
    $this->disk->assertExists($asset->path);
});

test('se borra el fichero de su disco original cuando cambia el disco de nuevas subidas', function () {
    $media = ($this->resource)();
    $new = Storage::fake('nuevas-subidas');
    $new->put($media->path, 'otro objeto en la misma ruta');
    config(['filesystems.media' => 'nuevas-subidas']);
    $this->actingAs($this->user)->deleteJson(route('media.destroy', [$media, 'brand_id' => $this->brand->uuid]))->assertOk();
    $this->disk->assertMissing($media->path);
    $new->assertExists($media->path);
});

test('un GIF de Recursos puede ser logotipo en web API y MCP pero no marca de agua', function () {
    $id = ($this->resource)(['mime' => 'image/gif'])->uuid;
    $logos = ['logos' => [$id]];
    $this->withToken($this->key)->putJson(route('api.studio.kit.update', $this->brand), $logos)->assertOk()->assertJsonPath('logos', [$id]);
    [$error, $kit] = $this->callTool($this->key, 'manage_brand_kit', ['brand_id' => $this->brand->uuid, 'kit' => $logos]);
    expect($error)->toBeFalse()->and($kit['logos'])->toBe([$id]);
    $url = route('studio.kit.update', $this->brand);
    $this->actingAs($this->user)->putJson($url, $logos)->assertOk();
    $this->putJson($url, ['watermark' => ['logo_id' => $id]])->assertUnprocessable()->assertJsonValidationErrors('watermark.logo_id');
});

test('la exportación protege su propia marca de agua aunque cambie el kit', function (string $status) {
    $image = ($this->resource)();
    $studio = app(StudioService::class);
    $design = $studio->create($this->user, $this->brand, ['name' => 'Portada', 'document' => StudioDocument::blank()]);
    $studio->updateKit($this->user, $this->brand, ['logos' => [$image->uuid], 'watermark' => ['enabled' => true, 'logo_id' => $image->uuid]]);
    $export = app(StudioRenderer::class)->export($this->user, $design, ['revision' => 1, 'format' => 'png', 'pages' => ['page_1']]);
    $export->update(['status' => $status]);
    $studio->updateKit($this->user, $this->brand, ['logos' => [], 'watermark' => ['enabled' => false, 'logo_id' => null]]);
    $this->actingAs($this->user)->deleteJson(route('media.destroy', [$image, 'brand_id' => $this->brand->uuid]))
        ->assertConflict()->assertJsonPath('message', 'La imagen se usa como marca de agua en una exportación pendiente.');
    $this->assertDatabaseHas('studio_assets', ['media_asset_id' => $image->id]);
    $this->disk->assertExists($image->path);
})->with(['pending', 'processing', 'failed']);

test('la carrera al exportar revierte la fila e identifica watermark', function () {
    $image = ($this->resource)();
    $studio = app(StudioService::class);
    $design = $studio->create($this->user, $this->brand, ['name' => 'Portada', 'document' => StudioDocument::blank()]);
    $studio->updateKit($this->user, $this->brand, ['logos' => [$image->uuid], 'watermark' => ['enabled' => true, 'logo_id' => $image->uuid]]);
    DesignExport::creating(fn () => StudioAsset::withoutUserScope()->where('media_asset_id', $image->id)->delete());
    expect(fn () => app(StudioRenderer::class)->export($this->user, $design, ['revision' => 1, 'format' => 'png', 'pages' => ['page_1']]))
        ->toThrow(function (ValidationException $e) {
            expect($e->errors())->toHaveKey('watermark');
        });
    $this->assertDatabaseCount('studio_design_exports', 0);
});

test('la carrera al editar o restaurar revierte el documento y la revisión', function (string $action) {
    $image = ($this->resource)();
    $studio = app(StudioService::class);
    $design = $studio->createFromImage($this->user, $this->brand, $image->id);
    $document = $design->document;
    $version = DesignRevision::withoutUserScope()->sole()->uuid;
    $blank = StudioDocument::blank();
    $design = $studio->update($this->user, $design, ['name' => 'Sin foto', 'revision' => 1, 'document' => $blank]);
    Design::updating(fn () => StudioAsset::withoutUserScope()->where('media_asset_id', $image->id)->delete());
    expect(fn () => $action === 'update'
        ? $studio->update($this->user, $design, ['name' => 'Con foto', 'revision' => 2, 'document' => $document])
        : $studio->restoreVersion($this->user, $design, $version, 2))->toThrow(function (ValidationException $e) {
            expect($e->errors())->toHaveKey('document');
        });
    $this->assertDatabaseCount('studio_design_revisions', 2);
    expect($design->refresh()->revision)->toBe(2)->and($design->document)->toBe($blank);
})->with(['update', 'restoreVersion']);

test('la denegación del permiso adicional deja motivo en auditoría', function (string $channel) {
    $media = ($this->resource)();
    $key = $this->mcpKey($this->user, ['media:write']);
    $context = ['brand_id' => $this->brand->uuid];
    if ($channel === 'api') {
        $this->withToken($key)->deleteJson(route('api.media.destroy', [$media] + $context))->assertForbidden();
    } else {
        [$error, $message] = $this->callTool($key, 'delete_media', ['media_id' => $media->uuid] + $context);
        expect($error)->toBeTrue()->and($message)->toBe('403: Falta el permiso designs:write.');
    }
    $this->assertDatabaseHas('audit_logs', ['channel' => $channel, 'action' => 'delete_media', 'user_id' => $this->user->id,
        'outcome' => 'denied', 'detail' => 'Falta el permiso designs:write']);
})->with(['api', 'mcp']);

test('delete_media declara su borrado irreversible en MCP', function () {
    $tool = (new DeleteMedia)->toArray();
    expect($tool['description'])->toContain('irreversible')->and($tool['annotations']['destructiveHint'])->toBeTrue();
});

test('el borrado revisa el historial antes del bloqueo y detecta una revisión intercalada', function () {
    $image = ($this->resource)();
    $studio = app(StudioService::class);
    $design = $studio->create($this->user, $this->brand, ['name' => 'Portada', 'document' => StudioDocument::blank()]);
    $level = DB::transactionLevel();
    $scans = [];
    DB::listen(function ($query) use (&$scans, $studio, $design, $image) {
        if (! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, 'studio_revision_resources')) {
            return;
        }
        $scans[] = DB::transactionLevel();
        if (count($scans) === 1) {
            $document = $design->document;
            $document['pages'][0]['elements'][] = ['id' => 'foto', 'type' => 'image', 'asset_id' => $image->uuid,
                'x' => 0, 'y' => 0, 'width' => 50, 'height' => 50];
            $studio->update($this->user, $design, ['name' => 'Ahora con foto', 'revision' => 1, 'document' => $document]);
        }
    });
    $this->actingAs($this->user)->deleteJson(route('media.destroy', [$image, 'brand_id' => $this->brand->uuid]))->assertConflict();
    expect($scans[0])->toBe($level);
    $this->disk->assertExists($image->path);
});

test('Identidad permite retirar un logotipo antiguo no disponible y solo presenta los vigentes del kit', function () {
    $logo = ($this->resource)();
    $removed = ($this->resource)();
    ($this->resource)();
    app(StudioService::class)->updateKit($this->user, $this->brand, ['logos' => [$logo->uuid, $removed->uuid]]);
    StudioAsset::ownedBy($this->user)->where('brand_id', $this->brand->id)->where('media_asset_id', $removed->id)->delete();
    $props = app(StudioEditor::class)->identityProps($this->user, $this->brand);
    expect($props['kit']['logos'])->toBe([$logo->uuid, $removed->uuid])
        ->and(array_column($props['assets'], 'id'))->toBe([$logo->uuid]);
});
