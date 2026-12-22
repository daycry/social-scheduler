<?php

use App\Models\Autolist;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\ResourceFolder;
use App\Models\Studio\BrandKit;
use App\Models\Studio\DesignExport;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use App\Services\Media\ResourceUsage;
use App\Services\MediaUploadService;
use App\Services\Studio\StudioDocumentMigration;
use App\Services\Studio\StudioService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Support\McpClient;

uses(McpClient::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->actingAs($this->user);
    $this->url = "/brands/{$this->brand->uuid}/resources";
    $this->file = function ($options = []) {
        $asset = MediaAsset::factory()->for($this->user)->create($options + ['width' => 100, 'height' => 100]);
        StudioAsset::create(['brand_id' => $this->brand->id, 'media_asset_id' => $asset->id]);

        return $asset;
    };
});

test('la revisión vigente sustituye las referencias y el backfill es repetible', function () {
    $a = ($this->file)();
    $b = ($this->file)();
    $studio = app(StudioService::class);
    $design = $studio->createFromImage($this->user, $this->brand, $a->id);
    $refs = fn () => DB::table('studio_design_resources')->where('design_id', $design->id)->pluck('media_asset_id')->all();
    expect($refs())->toBe([$a->id]);
    $doc = $design->document;
    $doc['pages'][0]['elements'][0]['asset_id'] = $b->uuid;
    $studio->update($this->user, $design, ['name' => 'Nuevo', 'revision' => 1, 'document' => $doc]);
    expect($refs())->toBe([$b->id]);
    DB::table('studio_design_resources')->delete();
    $files = glob(database_path('migrations/2026_12_11_*_backfill_studio_resource_indexes.php'));
    expect($files)->toHaveCount(1);
    $migration = require $files[0];
    $migration->up();
    $migration->up();
    expect($refs())->toBe([$b->id]);
    $this->getJson($this->url.'?unused=1')->assertOk()->assertJsonCount(0, 'media');
});

test('los filtros combinados y el cursor coinciden entre canales', function () {
    $old = ($this->file)(['created_at' => '2025-01-01', 'size' => 40]);
    $files = collect();
    foreach ([['A', 50], ['B', 70], ['C', 200], ['D', 60]] as [$name,$size]) {
        $files->push(($this->file)(['original_name' => "Cartel $name", 'created_at' => '2026-12-01', 'size' => $size]));
    }
    foreach ([
        'date_to=2025-01-01' => [$old->uuid],
        'date_from=2026-12-01' => $files->reverse()->pluck('uuid')->values()->all(),
        'min_size=70&max_size=70' => [$files[1]->uuid],
    ] as $query => $ids) {
        expect(array_column($this->getJson($this->url.'?'.$query)->assertOk()->json('media'), 'id'))->toBe($ids);
    }
    $design = app(StudioService::class)->createFromImage($this->user, $this->brand, $old->id);
    DesignExport::create(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'design_id' => $design->id, 'revision' => 1, 'pages' => [0], 'format' => 'png', 'created_at' => now()->subDays(60), 'status' => 'ready', 'media_ids' => $files->take(3)->pluck('uuid')]);
    $filters = ['brand_id' => $this->brand->uuid, 'search' => 'Cartel', 'kind' => 'image', 'date_from' => '2026-12-01', 'date_to' => '2026-12-01', 'min_size' => 40, 'max_size' => 100, 'origin' => 'export', 'unused' => 1, 'sort' => 'name'];
    $expected = $files->take(2)->pluck('uuid')->all();
    $key = $this->mcpKey($this->user);
    foreach ([$this->url, '/api/v1/media'] as $url) {
        $page = $this->actingAs($this->user)->withToken($key)->getJson($url.'?'.http_build_query($filters))->assertOk()->json();
        expect(array_column($page['media'], 'id'))->toBe($expected);
    }
    [$error,$page] = $this->callTool($key, 'list_media', $filters);
    expect($error)->toBeFalse()->and(array_column($page['media'], 'id'))->toBe($expected);
    $first = $this->actingAs($this->user)->getJson($this->url.'?limit=1&max_size=100')->assertOk()->json();
    $this->getJson($this->url.'?max_size=110&cursor='.urlencode($first['next_cursor']))->assertUnprocessable();
});

test('el detalle enumera usos y vínculos visibles con paridad', function () {
    $file = ($this->file)();
    $other = Brand::factory()->for($this->user)->create();
    StudioAsset::create(['brand_id' => $other->id, 'media_asset_id' => $file->id]);
    $post = Post::factory()->for($this->user)->for($this->brand)->create();
    $post->media()->attach($file->id, ['position' => 0]);
    BrandKit::updateOrCreate(['brand_id' => $this->brand->id], ['palette' => [], 'fonts' => [], 'logos' => [$file->uuid]]);
    app(StudioService::class)->createFromImage($this->user, $this->brand, $file->id);
    $path = $this->url.'/'.$file->uuid.'/uses';
    $result = $this->getJson($path)->assertOk()->json();
    expect(array_column($result['uses'], 'type'))->toEqualCanonicalizing(['post', 'design', 'kit', 'brand']);
    // Los enlaces a las páginas solo los recibe la web.
    $result['uses'] = array_map(fn ($use) => Arr::except($use, 'url'), $result['uses']);
    $key = $this->mcpKey($this->user);
    $this->withToken($key)->getJson('/api/v1'.$path)->assertExactJson($result);
    [$error,$data] = $this->callTool($key, 'manage_resources', ['action' => 'uses', 'brand_id' => $this->brand->uuid, 'media_id' => $file->uuid]);
    expect($error)->toBeFalse()->and($data)->toEqual($result);
    $this->actingAs(User::factory()->create())->getJson($path)->assertNotFound();
});

test('un lote conserva los protegidos y distingue quitar de borrar', function () {
    $a = ($this->file)();
    $b = ($this->file)();
    app(StudioService::class)->createFromImage($this->user, $this->brand, $a->id);
    $other = Brand::factory()->for($this->user)->create();
    StudioAsset::create(['brand_id' => $other->id, 'media_asset_id' => $b->id]);
    $batch = fn ($op, $ids) => $this->postJson($this->url.'/batch', ['operation' => $op, 'media_ids' => $ids]);
    $batch('delete', [$b->uuid])->assertConflict();
    $batch('unlink', [$a->uuid, $b->uuid])->assertOk()->assertJsonPath('results.0.status', 409)->assertJsonPath('results.1.status', 200);
    $batch('unlink', [$a->uuid])->assertConflict()->assertJsonPath('results.0.id', $a->uuid);
    expect(MediaAsset::count())->toBe(2)->and(StudioAsset::where('brand_id', $this->brand->id)->pluck('media_asset_id')->all())->toBe([$a->id]);
});

test('quitar de esta marca conserva el documento vigente y libera el vínculo sin uso por los tres canales', function (string $channel) {
    $used = ($this->file)();
    $unused = ($this->file)();
    app(StudioService::class)->createFromImage($this->user, $this->brand, $used->id);
    $key = $this->mcpKey($this->user, ['resources:batch']);
    $payload = ['operation' => 'unlink', 'media_ids' => [$used->uuid, $unused->uuid]];
    if ($channel === 'mcp') {
        [$error, $data] = $this->callTool($key, 'manage_resources', ['action' => 'batch', 'brand_id' => $this->brand->uuid] + $payload);
        expect($error)->toBeFalse();
    } else {
        $url = ($channel === 'api' ? '/api/v1' : '').$this->url.'/batch';
        $data = $this->withToken($key)->postJson($url, $payload)->assertOk()->json();
    }
    expect(array_column($data['results'], 'status'))->toBe([409, 200])
        ->and(StudioAsset::where('brand_id', $this->brand->id)->pluck('media_asset_id')->all())->toBe([$used->id])
        ->and($unused->fresh())->not->toBeNull();
})->with(['web', 'api', 'mcp']);

test('el lote limita tamaño y frecuencia en cada canal', function ($channel) {
    $file = ($this->file)();
    $key = $this->mcpKey($this->user);
    $send = function ($ids, $status) use ($channel, $key) {
        $data = ['operation' => 'move', 'parent_id' => null, 'media_ids' => $ids];
        if ($channel === 'mcp') {
            [$failed,$result] = $this->callTool($key, 'manage_resources', ['action' => 'batch', 'brand_id' => $this->brand->uuid] + $data);
            expect($failed)->toBe($status !== 200);
            if ($failed) {
                expect($result)->toContain((string) $status);
            }
        } else {
            $response = $this->withToken($key)->postJson(($channel === 'api' ? '/api/v1' : '').$this->url.'/batch', $data)->assertStatus($status);
            if ($status === 429) {
                expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);
            }
        }
    };
    $send(array_map(fn () => (string) Str::uuid7(), range(1, 51)), 422);
    foreach (range(1, 30) as $i) {
        $send([$file->uuid], 200);
    }
    $send([$file->uuid], 429);
})->with(['web', 'api', 'mcp']);

test('el historial de otra marca sigue protegido después de quitar allí el vínculo', function () {
    $file = ($this->file)();
    $other = Brand::factory()->for($this->user)->create();
    $studio = app(StudioService::class);
    $design = $studio->createFromImage($this->user, $other, $file->id);
    $studio->archive($this->user, $design);
    $data = ['operation' => 'unlink', 'media_ids' => [$file->uuid]];
    $this->postJson("/brands/$other->uuid/resources/batch", $data)->assertOk();
    $reason = $this->postJson($this->url.'/batch', ['operation' => 'delete'] + $data)->assertConflict()->json('results.0.reason');
    expect($reason)->toContain('historial del diseño archivado', $design->name, 'Restaura');
    expect($file->fresh())->not->toBeNull();
});

test('restaurar un diseño archivado recupera sus recursos desvinculados', function () {
    $file = ($this->file)();
    $studio = app(StudioService::class);
    $design = $studio->createFromImage($this->user, $this->brand, $file->id);
    $studio->archive($this->user, $design);
    $this->postJson($this->url.'/batch', ['operation' => 'unlink', 'media_ids' => [$file->uuid]])->assertOk();
    $studio->restore($this->user, $design);
    $this->getJson($this->url.'/'.$file->uuid.'/uses')->assertOk()->assertJsonPath('uses.0.id', $design->uuid);
});

test('la marca ajena no se revela en usos ni en conflictos, y cada canal exige su habilidad', function () {
    $file = ($this->file)();
    $outsider = User::factory()->create();
    $hidden = Brand::factory()->for($outsider)->create(['name' => 'Marca privada']);
    $foreign = MediaAsset::factory()->for($outsider)->create(['original_name' => 'privado.jpg']);
    StudioAsset::withoutUserScope()->create(['user_id' => $outsider->id, 'brand_id' => $hidden->id, 'media_asset_id' => $foreign->id]);
    $foreignKey = $this->mcpKey($outsider);
    app('auth')->forgetGuards();
    $foreignUrl = '/api/v1/brands/'.$hidden->uuid.'/resources';
    $this->withToken($foreignKey)->getJson($foreignUrl.'/'.$file->uuid.'/uses')->assertNotFound()->assertDontSee($file->original_name);
    $mixed = ['operation' => 'compose', 'media_ids' => [$foreign->uuid, $file->uuid]];
    $this->postJson($foreignUrl.'/batch', $mixed)->assertOk()->assertJsonPath('results.0.status', 200)
        ->assertJsonPath('results.1', ['id' => $file->uuid, 'status' => 404, 'reason' => 'Recurso o carpeta no disponible.'])->assertDontSee($file->original_name);
    [$error, $uses] = $this->callTool($foreignKey, 'manage_resources', ['action' => 'uses', 'brand_id' => $hidden->uuid, 'media_id' => $file->uuid]);
    expect($error)->toBeTrue()->and($uses)->not->toContain($file->original_name);
    [$error, $result] = $this->callTool($foreignKey, 'manage_resources', ['action' => 'batch', 'brand_id' => $hidden->uuid] + $mixed);
    expect($error)->toBeFalse()->and(array_column($result['results'], 'status'))->toBe([200, 404]);
    $this->actingAs($this->user);
    app(StudioService::class)->createFromImage($this->user, $this->brand, $file->id);
    $url = $this->url.'/'.$file->uuid.'/uses';
    $this->getJson($this->url.'/'.$foreign->uuid.'/uses')->assertNotFound()->assertDontSee($foreign->original_name);
    $data = ['operation' => 'delete', 'media_ids' => [$file->uuid]];
    $this->postJson($this->url.'/batch', $data)->assertConflict()->assertDontSee($hidden->name)->assertDontSee($hidden->uuid);
    $key = $this->mcpKey($this->user, ['resources:write']);
    app('auth')->forgetGuards();
    $this->withToken($key)->getJson('/api/v1'.$url)->assertForbidden();
    $this->postJson('/api/v1'.$this->url.'/batch', $data)->assertForbidden();
    foreach (['uses', 'batch'] as $action) {
        [$failed,$reason] = $this->callTool($key, 'manage_resources', ['action' => $action, 'brand_id' => $this->brand->uuid, 'media_id' => $file->uuid] + $data);
        expect($failed)->toBeTrue()->and($reason)->toContain('resources:'.$action);
    }
    $key = $this->mcpKey($this->user, ['resources:batch']);
    [$failed,$result] = $this->callTool($key, 'manage_resources', ['action' => 'batch', 'brand_id' => $this->brand->uuid] + $data);
    expect($failed)->toBeTrue()->and($result['results'][0]['status'])->toBe(409);
    expect(json_encode($result))->not->toContain($hidden->uuid, $hidden->name);
    $this->assertDatabaseHas('audit_logs', ['action' => 'resource_batch_delete', 'channel' => 'mcp', 'outcome' => 'error']);
    $this->assertDatabaseHas('audit_logs', ['action' => 'manage_resources', 'brand_id' => $this->brand->id, 'channel' => 'mcp', 'outcome' => 'error']);
});

test('el detalle de Sin clasificar muestra usos del archivo y excluye recursos exclusivos de otra marca', function () {
    $file = MediaAsset::factory()->for($this->user)->create();
    $post = Post::factory()->for($this->user)->for($this->brand)->create();
    $post->media()->attach($file->id, ['position' => 0]);
    $url = $this->url.'/'.$file->uuid.'/uses';
    $this->getJson($url.'?scope=unclassified')->assertOk()->assertJsonPath('uses.0.id', $post->uuid);
    $this->getJson($url)->assertNotFound();
    $other = Brand::factory()->for($this->user)->create();
    StudioAsset::create(['brand_id' => $other->id, 'media_asset_id' => $file->id]);
    $this->getJson($url.'?scope=unclassified')->assertNotFound();
});

test('mover, componer y borrar conservan orden y auditoría en los tres canales', function (string $channel) {
    $a = ($this->file)();
    $b = ($this->file)();
    $ids = [$b->uuid, $a->uuid];
    $key = $this->mcpKey($this->user, ['resources:batch']);
    $send = function (string $op, array $fields = []) use ($ids, $key, $channel) {
        $data = ['operation' => $op, 'media_ids' => $ids] + $fields;
        if ($channel === 'mcp') {
            [$failed,$result] = $this->callTool($key, 'manage_resources', ['action' => 'batch', 'brand_id' => $this->brand->uuid] + $data);
            expect($failed)->toBeFalse();

            return $result;
        }

        return $this->withToken($key)->postJson(($channel === 'api' ? '/api/v1' : '').$this->url.'/batch', $data)->assertOk()->json();
    };
    $folder = ResourceFolder::create(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'name' => 'Campaña']);
    $result = $send('move', ['parent_id' => $folder->uuid]);
    expect(array_column($result['results'], 'id'))->toBe($ids)->and(StudioAsset::where('folder_id', $folder->id)->count())->toBe(2);
    parse_str(parse_url($send('compose')['url'], PHP_URL_QUERY), $query);
    expect($query['media_ids'])->toBe($ids);
    expect($send('delete')['succeeded'])->toBe(2)->and(MediaAsset::count())->toBe(0);
    $this->assertDatabaseHas('audit_logs', ['action' => 'resource_batch_delete', 'channel' => $channel, 'outcome' => 'ok', 'resource_uuid' => $a->uuid]);
})->with(['web', 'api', 'mcp']);

test('el compositor recibe la selección de la marca en orden', function () {
    $a = ($this->file)();
    $b = ($this->file)();
    $url = "/brands/{$this->brand->uuid}/posts/create?";
    $this->get($url.http_build_query(['media_ids' => [$b->uuid, $a->uuid]]))->assertInertia(fn (AssertableInertia $page) => $page->where('initialMedia.0.id', $b->uuid)->where('initialMedia.1.id', $a->uuid));
    $this->get($url.http_build_query(['media_ids' => [(string) Str::uuid7()]]))->assertNotFound();
});

test('un UUID pendiente o una excepción inesperada no corta los resultados ni su auditoría', function () {
    Exceptions::fake();
    $a = ($this->file)();
    $b = ($this->file)();
    $pending = ($this->file)(['status' => MediaAsset::STATUS_PENDING]);
    $unexpected = new RuntimeException('detalle interno de prueba');
    MediaAsset::deleting(function ($asset) use ($b, $unexpected) {
        if ($asset->is($b)) {
            throw $unexpected;
        }
    });
    $ids = [$a->uuid, $b->uuid, $pending->uuid];
    $result = $this->postJson($this->url.'/batch', ['operation' => 'delete', 'media_ids' => $ids])
        ->assertOk()->assertDontSee($unexpected->getMessage())->assertJsonPath('succeeded', 1)->json();
    expect(array_column($result['results'], 'status'))->toBe([200, 500, 404]);
    Exceptions::assertReported(fn (RuntimeException $error) => $error === $unexpected);
    foreach (array_combine($ids, ['ok', 'error', 'denied']) as $uuid => $outcome) {
        $this->assertDatabaseHas('audit_logs', ['action' => 'resource_batch_delete', 'resource_uuid' => $uuid, 'outcome' => $outcome]);
    }
    expect($a->fresh())->toBeNull()->and($b->fresh())->not->toBeNull();
});

test('el borrado consulta las referencias de historial una vez por lote', function () {
    $design = app(StudioService::class)->createFromImage($this->user, $this->brand, ($this->file)()->id);
    $measure = function ($count) {
        $ids = collect(range(1, $count))->map(fn () => ($this->file)()->uuid)->all();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->postJson($this->url.'/batch', ['operation' => 'delete', 'media_ids' => $ids])->assertOk()->assertJsonPath('succeeded', $count);
        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'studio_revision_resources') || str_contains($sql, 'studio_design_revisions'));
        DB::disableQueryLog();

        return $queries->count();
    };
    expect($measure(1))->toBe(1)->and($measure(6))->toBe(1);
});

test('la procedencia usa el índice y refleja cambios de medios de la exportación', function () {
    $a = ($this->file)();
    $b = ($this->file)();
    $design = app(StudioService::class)->createFromImage($this->user, $this->brand, $a->id);
    $export = DesignExport::create(['brand_id' => $this->brand->id, 'design_id' => $design->id, 'revision' => 1, 'pages' => [0], 'format' => 'png', 'status' => 'ready', 'media_ids' => [$a->uuid]]);
    $this->assertDatabaseHas('studio_export_resources', ['export_id' => $export->id, 'media_asset_id' => $a->id]);
    $export->update(['media_ids' => [$b->uuid]]);
    $this->getJson($this->url.'?origin=export')->assertOk()->assertJsonCount(1, 'media')->assertJsonPath('media.0.id', $b->uuid);
    $this->assertDatabaseMissing('studio_export_resources', ['export_id' => $export->id, 'media_asset_id' => $a->id]);
});

test('las fechas abarcan el día local de la marca durante el cambio de hora', function () {
    $this->brand->update(['timezone' => 'Europe/Madrid']);
    $a = ($this->file)(['created_at' => '2026-03-28 23:00:00']);
    $b = ($this->file)(['created_at' => '2026-03-29 21:59:59']);
    ($this->file)(['created_at' => '2026-03-29 22:00:00']);
    $response = $this->getJson($this->url.'?date_from=2026-03-29&date_to=2026-03-29')->assertOk();
    expect(array_column($response->json('media'), 'id'))->toBe([$b->uuid, $a->uuid]);
});

test('los UUID en mayúsculas abren el compositor', function () {
    $a = ($this->file)();
    $this->get("/brands/{$this->brand->uuid}/posts/create?".http_build_query(['media_ids' => [strtoupper($a->uuid)]]))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('initialMedia.0.id', $a->uuid));
});

test('los UUID en mayúsculas se normalizan en el lote', function () {
    $a = ($this->file)();
    $this->postJson($this->url.'/batch', ['operation' => 'compose', 'media_ids' => [strtoupper($a->uuid)]])->assertOk()->assertJsonPath('results.0.id', $a->uuid);
});

test('componer no consume el cupo destructivo', function () {
    $a = ($this->file)();
    foreach (range(1, 30) as $i) {
        $this->postJson($this->url.'/batch', ['operation' => 'compose', 'media_ids' => [$a->uuid]])->assertOk();
    }
    $this->postJson($this->url.'/batch', ['operation' => 'unlink', 'media_ids' => [$a->uuid]])->assertOk();
});

test('el detalle limita las filas y el texto y conserva el total', function () {
    $file = ($this->file)();
    foreach (range(1, 55) as $i) {
        Post::factory()->for($this->user)->for($this->brand)->create(['text' => str_repeat('á', 150)])->media()->attach($file->id, ['position' => 0]);
    }
    $response = $this->getJson($this->url.'/'.$file->uuid.'/uses')->assertOk()->assertJsonPath('total', 55)->assertJsonCount(50, 'uses');
    expect(mb_strlen($response->json('uses.0.name')))->toBe(120);
});

test('el detalle y sin usar reconocen cada referencia protegida', function ($type) {
    $file = ($this->file)();
    $studio = app(StudioService::class);
    if ($type === 'series') {
        PostSeries::create(['brand_id' => $this->brand->id, 'frequency' => 'diaria', 'time_local' => '09:00', 'starts_on' => '2026-12-11', 'status' => PostSeries::ACTIVE, 'payload' => ['media' => [$file->id]]]);
    } elseif ($type === 'autolist') {
        $list = new Autolist;
        $list->brand_id = $this->brand->id;
        $list->fill(['name' => 'Cola', 'targets' => [], 'slots' => []])->save();
        $list->items()->create(['media' => [$file->id]]);
    } elseif ($type === 'history') {
        $design = $studio->createFromImage($this->user, $this->brand, $file->id);
        $studio->archive($this->user, $design);
    } else {
        $design = $studio->createFromImage($this->user, $this->brand, ($this->file)()->id);
        DesignExport::create(['brand_id' => $this->brand->id, 'design_id' => $design->id, 'revision' => 1, 'format' => 'png', 'pages' => [0], 'status' => 'pending', 'options' => ['watermark' => ['logo_id' => $file->uuid]]]);
    }
    $this->getJson($this->url.'/'.$file->uuid.'/uses')->assertOk()->assertJsonPath('uses.0.type', $type);
    $this->getJson($this->url.'?unused=1')->assertOk()->assertJsonCount(0, 'media');
})->with(['series', 'autolist', 'history', 'watermark']);

test('el backfill tolera referencias antiguas, ajenas y repetidas entre bloques', function () {
    $file = ($this->file)();
    $foreign = MediaAsset::factory()->for(User::factory())->create();
    $design = app(StudioService::class)->createFromImage($this->user, $this->brand, $file->id);
    $revision = DB::table('studio_design_revisions')->where('design_id', $design->id)->value('id');
    $export = DesignExport::create(['brand_id' => $this->brand->id, 'design_id' => $design->id, 'revision' => 1,
        'pages' => [0], 'format' => 'png', 'status' => 'ready']);
    $uuids = [$file->uuid, ...array_map(fn () => (string) Str::uuid7(), range(1, 200)), strtoupper($file->uuid), $foreign->uuid, null, 2, []];
    DB::table('studio_design_exports')->where('id', $export->id)->update(['media_ids' => json_encode($uuids)]);
    $document = json_encode(['pages' => [['elements' => array_map(fn ($id) => ['asset_id' => $id], $uuids)]]]);
    DB::table('studio_design_revisions')->where('id', $revision)->update(['document' => $document]);
    DB::table('studio_designs')->where('id', $design->id)->update(['document' => $document]);
    $migration = require database_path('migrations/2026_12_11_230200_backfill_studio_resource_indexes.php');
    $migration->up();
    foreach (['studio_design_resources', 'studio_revision_resources', 'studio_export_resources'] as $table) {
        DB::table($table)->delete();
    }
    $this->artisan('studio:reindex-resources')->assertSuccessful();
    $this->artisan('studio:reindex-resources')->assertSuccessful();
    foreach (['studio_design_resources', 'studio_revision_resources', 'studio_export_resources'] as $table) {
        expect(DB::table($table)->pluck('media_asset_id')->all())->toBe([$file->id]);
    }
});

test('la migración de índices reintenta cada tabla tras una creación parcial', function ($missing) {
    $original = DB::getDefaultConnection();
    config(['database.connections.partial' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    DB::setDefaultConnection('partial');
    try {
        $migration = require database_path('migrations/2026_12_11_230100_create_studio_resource_indexes.php');
        $migration->up();
        Schema::drop($missing);
        $migration->up();
        expect(Schema::hasTable('studio_revision_resources'))->toBeTrue()
            ->and(Schema::hasTable('studio_export_resources'))->toBeTrue();
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('partial');
    }
})->with(['studio_revision_resources', 'studio_export_resources']);

test('el borrado de cuenta libera las revisiones antes de la cascada de medios', function () {
    foreach (array_unique(['local', config('exports.disk')]) as $disk) {
        Storage::fake($disk);
    }
    $file = ($this->file)();
    app(StudioService::class)->createFromImage($this->user, $this->brand, $file->id);
    $refs = DB::table('studio_revision_resources')->where('media_asset_id', $file->id);
    expect($refs->exists())->toBeTrue();
    User::deleting(function () use ($refs) {
        expect($refs->exists())->toBeFalse();
    });
    $this->user->delete();
    $this->assertDatabaseMissing('media_assets', ['id' => $file->id]);
    $this->assertDatabaseMissing('users', ['id' => $this->user->id]);
});

test('la reescritura indexa el documento, sus revisiones y el checkpoint', function (bool $checkpoint) {
    $a = ($this->file)();
    $b = ($this->file)();
    $design = app(StudioService::class)->createFromImage($this->user, $this->brand, $a->id);
    app(StudioDocumentMigration::class)->rewrite(['asset_id'], function ($node) use ($b) {
        if (isset($node->asset_id)) {
            $node->asset_id = strtoupper($b->uuid);
        }
    }, 'Reinicia la exportación.', createRevision: $checkpoint);
    $refs = DB::table('studio_revision_resources')->orderBy('revision_id')->pluck('media_asset_id');
    expect(DB::table('studio_design_resources')->where('design_id', $design->id)->pluck('media_asset_id')->all())->toBe([$b->id])
        ->and($refs->all())->toBe($checkpoint ? [$b->id, $b->id] : [$b->id]);
})->with([false, true]);

test('la poda registra el error SQL de un archivo y sigue con el siguiente', function () {
    Storage::fake('local');
    $bad = MediaAsset::factory()->for($this->user)->create(['status' => MediaAsset::STATUS_PENDING]);
    $good = MediaAsset::factory()->for($this->user)->create(['status' => MediaAsset::STATUS_PENDING]);
    $this->travel(2)->days();
    MediaAsset::deleting(function ($asset) use ($bad) {
        if ($asset->is($bad)) {
            throw new QueryException('sqlite', 'delete', [], new PDOException('disk I/O error'));
        }
    });
    Log::spy();
    expect(app(MediaUploadService::class)->pruneAbandoned(24))->toBe(1)
        ->and($bad->fresh())->not->toBeNull()->and($good->fresh())->toBeNull();
    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $context['media_id'] === $bad->id)->once();
});

test('el borrado individual informa del bloqueo y conserva el vínculo', function () {
    $file = ($this->file)();
    MediaAsset::deleting(fn () => throw new QueryException('sqlite', 'delete', [], new PDOException('database is locked')));
    Log::spy();
    $this->deleteJson(route('media.destroy', $file), ['brand_id' => $this->brand->uuid])->assertConflict()->assertJsonFragment(['message' => 'Otro proceso está usando el archivo. Vuelve a intentarlo.']);
    $this->assertDatabaseHas('studio_assets', ['brand_id' => $this->brand->id, 'media_asset_id' => $file->id]);
    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $context['media_id'] === $file->id)->once();
});

test('el detalle acepta mayúsculas por los tres canales', function ($channel, $scope) {
    $asset = $scope === 'folder' ? ($this->file)() : MediaAsset::factory()->for($this->user)->create();
    $id = strtoupper($asset->uuid);
    $key = $this->mcpKey($this->user);
    if ($channel === 'mcp') {
        [$error, $data] = $this->callTool($key, 'manage_resources', ['action' => 'uses', 'brand_id' => $this->brand->uuid, 'media_id' => $id, 'scope' => $scope]);
        expect($error)->toBeFalse()->and($data['total'])->toBe(0);
    } else {
        $this->withToken($key)->getJson(($channel === 'api' ? '/api/v1' : '').$this->url."/$id/uses?scope=$scope")->assertOk()->assertJsonPath('total', 0);
    }
})->with(['web', 'api', 'mcp'])->with(['folder', 'unclassified']);

test('sin usar excluye los logos reintentables sin correlacionar exportaciones por archivo', function () {
    $logo = ($this->file)();
    $free = ($this->file)();
    $design = app(StudioService::class)->createFromImage($this->user, $this->brand, ($this->file)()->id);
    foreach ([['failed', $logo->uuid], ['pending', null], ['ready', $free->uuid]] as [$status, $uuid]) {
        DesignExport::create(['brand_id' => $this->brand->id, 'design_id' => $design->id, 'revision' => 1,
            'format' => 'png', 'pages' => [0], 'status' => $status, 'options' => ['watermark' => ['logo_id' => $uuid]]]);
    }
    $query = MediaAsset::ownedBy($this->user);
    app(ResourceUsage::class)->filterUnused($query, $this->user->id);
    expect($query->pluck('uuid')->all())->toBe([$free->uuid]);
    $sql = str_replace(['"', '`'], '', $query->toSql());
    expect($sql)->toContain('media_assets.uuid not in (select')->not->toContain("'watermark' as type");
});
