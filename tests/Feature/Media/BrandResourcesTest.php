<?php

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Studio\Design;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use App\Services\Media\ResourceBackfill;
use App\Services\Media\ResourceLibrary;
use App\Services\MediaUploadService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Tests\Support\McpClient;

uses(McpClient::class);

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->brand = Brand::factory()->for($this->owner)->create();
    $this->actingAs($this->owner);
    $this->base = "/brands/{$this->brand->uuid}/resources";
    $this->action = fn ($action, $data = []) => $this->postJson($this->base.'/actions', ['action' => $action] + $data);
    $this->folder = fn ($name, $parent = null) => ($this->action)('create_folder', ['name' => $name, 'parent_id' => $parent])->assertOk()->json('id');
});

test('las carpetas validan nombres entre hermanas, ciclos y la altura del subárbol', function () {
    $a = ($this->folder)('Fotos');
    expect(Str::isUuid($a, 7))->toBeTrue();
    ($this->action)('create_folder', ['name' => 'fotos'])->assertConflict();
    $b = ($this->folder)('Fotos', $a);
    ($this->action)('create_folder', ['name' => 'FOTOS', 'parent_id' => $a])->assertConflict();
    foreach ([$a, $b] as $parent) {
        ($this->action)('move_folder', ['folder_id' => $a, 'parent_id' => $parent])->assertUnprocessable();
    }
    $leaf = $b;
    foreach (range(3, 6) as $level) {
        $leaf = ($this->folder)("Nivel $level", $leaf);
    }
    $this->getJson($this->base.'?folder_id='.$leaf)->assertOk()->assertJsonCount(6, 'path')->assertJsonPath('path.0.id', $a)->assertJsonPath('path.5.id', $leaf);
    ($this->action)('create_folder', ['name' => 'Siete', 'parent_id' => $leaf])->assertUnprocessable();
    $other = ($this->folder)('Otra');
    ($this->action)('move_folder', ['folder_id' => $a, 'parent_id' => $other])->assertUnprocessable();
});

test('el borrado confirmado promueve solo el contenido directo y un destino retirado conserva el origen', function () {
    $a = ($this->folder)('Mes');
    $b = ($this->folder)('Semana', $a);
    ($this->action)('move_folder', ['folder_id' => $a, 'parent_id' => (string) Str::uuid7()])->assertNotFound();
    $child = ($this->folder)('Día', $b);
    $collision = ($this->folder)('DÍA', $a);
    $media = MediaAsset::factory()->for($this->owner)->create();
    $other = Brand::factory()->for($this->owner)->create();
    foreach ([$this->brand, $other] as $brand) {
        StudioAsset::create(['brand_id' => $brand->id, 'media_asset_id' => $media->id]);
    }
    ($this->action)('move_media', ['media_id' => $media->uuid, 'parent_id' => $b])->assertOk();
    ($this->action)('delete_folder', ['folder_id' => $b])->assertConflict();
    ($this->action)('delete_folder', ['folder_id' => $b, 'confirmed' => true])->assertConflict();
    ($this->action)('delete_folder', ['folder_id' => $collision])->assertOk();
    ($this->action)('delete_folder', ['folder_id' => $b, 'confirmed' => true])->assertOk();
    ($this->action)('move_media', ['media_id' => $media->uuid, 'parent_id' => $b])->assertConflict();
    ($this->action)('move_folder', ['folder_id' => $child, 'parent_id' => $b])->assertConflict();
    $id = DB::table('resource_folders')->where('uuid', $a)->value('id');
    expect(DB::table('resource_folders')->where('uuid', $child)->value('parent_id'))->toBe($id)
        ->and(StudioAsset::where('brand_id', $this->brand->id)->value('folder_id'))->toBe($id)
        ->and(StudioAsset::where('brand_id', $other->id)->value('folder_id'))->toBeNull()
        ->and(MediaAsset::count())->toBe(1);
});

test('los huérfanos se comparten entre vistas del propietario hasta añadirlos a una marca', function () {
    $media = MediaAsset::factory()->for($this->owner)->create(['kind' => 'pdf']);
    $other = Brand::factory()->for($this->owner)->create();
    $urls = [$this->base, "/brands/{$other->uuid}/resources"];
    foreach ($urls as $url) {
        $this->getJson("$url?scope=unclassified")->assertOk()->assertJsonPath('media.0.id', $media->uuid);
    }
    ($this->action)('attach', ['media_id' => $media->uuid])->assertOk();
    foreach ($urls as $url) {
        $this->getJson("$url?scope=unclassified")->assertOk()->assertJsonCount(0, 'media');
    }
    $this->actingAs(User::factory()->create())->getJson($this->base)->assertNotFound();
});

test('mil vínculos con empates se recorren entre canales con cursor ligado al ámbito', function () {
    $assets = MediaAsset::factory()->for($this->owner)->count(1000)->create();
    foreach ($assets->chunk(100) as $chunk) {
        StudioAsset::insert($chunk->map(fn ($m) => ['user_id' => $this->owner->id, 'brand_id' => $this->brand->id, 'media_asset_id' => $m->id])->values()->all());
    }
    $this->get($this->base)->assertInertia(fn (AssertableInertia $page) => $page->component('Resources/Index')->has('initial.media', 50)->where('initial.has_more', true));
    $this->getJson($this->base.'?scope=picker')->assertOk()->assertJsonCount(50, 'media')->assertJsonStructure(['folders'])->assertJsonMissingPath('quota')->assertJsonMissingPath('path');
    $first = $this->getJson($this->base.'?sort=name')->assertOk()->assertJsonCount(50, 'media')->json();
    $this->withToken($this->owner->createToken('test', ['media:read'])->plainTextToken);
    $api = '/api/v1/media?brand_id='.$this->brand->uuid.'&sort=name';
    $this->getJson($api)->assertOk()->assertJsonPath('media.0.id', $first['media'][0]['id']);
    $key = $this->mcpKey($this->owner, ['media:read']);
    [$error, $second] = $this->callTool($key, 'list_media', ['brand_id' => $this->brand->uuid, 'sort' => 'name', 'cursor' => $first['next_cursor']]);
    expect($error)->toBeFalse()->and(array_column($second['media'], 'id'))->toBe($assets->slice(50, 50)->pluck('uuid')->all());
    $this->withToken($key);
    $ids = array_column($first['media'], 'id');
    $cursor = $first['next_cursor'];
    $this->actingAs($this->owner);
    $folder = ($this->folder)('Separada');
    $other = Brand::factory()->for($this->owner)->create();
    $this->getJson($api.'&folder_id='.$folder.'&cursor='.$cursor)->assertUnprocessable();
    $this->actingAs($this->owner)->getJson("/brands/$other->uuid/resources?sort=name&cursor=".$cursor)->assertUnprocessable();
    $this->getJson($api.'&scope=unclassified&cursor='.$cursor)->assertUnprocessable();
    $this->actingAs($this->owner)->getJson($this->base.'?cursor='.$cursor)->assertUnprocessable();
    while ($cursor) {
        $next = $this->getJson($api.'&cursor='.$cursor)->assertOk()->json();
        array_push($ids, ...array_column($next['media'], 'id'));
        $cursor = $next['next_cursor'];
    }
    expect($ids)->toBe($assets->pluck('uuid')->all());
    $anotherUser = User::factory()->create();
    $anotherBrand = Brand::factory()->for($anotherUser)->create();
    $this->actingAs($anotherUser)->getJson("/brands/$anotherBrand->uuid/resources?sort=name&cursor=".$first['next_cursor'])->assertUnprocessable();
});

test('la cuota cuenta las reservas de otras marcas y cancelar permite reutilizar el espacio', function () {
    config(['media.quota_bytes' => 100]);
    $other = Brand::factory()->for($this->owner)->create();
    $payload = ['name' => 'logo.png', 'mime' => 'image/png', 'size' => 60];
    $first = $this->postJson($this->base.'/uploads', $payload)->assertCreated()->json('asset.id');
    $next = "/brands/{$other->uuid}/resources/uploads";
    $this->postJson($next, $payload)->assertUnprocessable()->assertJsonMissingPath('upload');
    $this->deleteJson("/media/$first")->assertSuccessful();
    $this->postJson($next, $payload)->assertCreated();
});

test('el backfill es repetible y conserva el vínculo anterior', function () {
    $media = MediaAsset::factory()->for($this->owner)->create();
    $post = Post::factory()->for($this->brand)->for($this->owner)->create();
    $post->media()->attach($media->id, ['position' => 0]);
    $more = MediaAsset::factory()->for($this->owner)->count(3)->create();
    $target = PostTarget::factory()->create(['post_id' => $post->id]);
    DB::table('post_target_media')->insert(['post_target_id' => $target->id, 'media_asset_id' => $more[0]->id, 'cover_id' => $more[1]->id, 'position' => 0]);
    Design::create(['brand_id' => $this->brand->id, 'name' => 'Diseño', 'width' => 100, 'height' => 100, 'page_count' => 1,
        'document' => ['pages' => [['tracks' => [['asset_id' => $more[2]->uuid]]]]]]);
    $legacy = Design::create(['brand_id' => $this->brand->id, 'name' => 'Antiguo', 'width' => 100, 'height' => 100, 'page_count' => 1, 'document' => []]);
    DB::table('studio_designs')->where('id', $legacy->id)->update(['document' => '"antiguo"']);
    app(ResourceBackfill::class)->run();
    $folder = ($this->folder)('Archivo');
    ($this->action)('move_media', ['media_id' => $media->uuid, 'parent_id' => $folder])->assertOk();
    app(ResourceBackfill::class)->run();
    expect(StudioAsset::pluck('media_asset_id')->all())->toEqualCanonicalizing([$media->id, ...$more->pluck('id')])
        ->and(StudioAsset::where('media_asset_id', $media->id)->value('folder_id'))->not->toBeNull();
});

test('el selector conserva la vista previa de marca y busca nombres literales en todas las carpetas', function (string $scope) {
    foreach (['0_% real', '100 cosas', '0x3'] as $name) {
        $asset = MediaAsset::factory()->for($this->owner)->create(['original_name' => $name]);
        StudioAsset::create(['brand_id' => $this->brand->id, 'media_asset_id' => $asset->id]);
    }
    $asset = MediaAsset::where('original_name', '0_% real')->firstOrFail();
    $folder = ($this->folder)('Históricos');
    ($this->action)('move_media', ['media_id' => $asset->uuid, 'parent_id' => $folder])->assertOk();
    $this->getJson($this->base."?scope=$scope&search=0_%25")->assertOk()->assertJsonCount(1, 'media')
        ->assertJsonPath('media.0.folder_id', $folder)->assertJsonPath('media.0.preview_url', route('studio.assets.file', [$this->brand, $asset->uuid], false));
    $this->getJson($this->base."?scope=$scope&search=0")->assertOk()->assertJsonCount(3, 'media');
    $this->getJson($this->base."?scope=$scope&min_size=0")->assertOk()->assertJsonCount(3, 'media');
    $pdf = MediaAsset::factory()->for($this->owner)->create(['kind' => 'pdf']);
    StudioAsset::create(['brand_id' => $this->brand->id, 'media_asset_id' => $pdf->id]);
    $this->getJson($this->base."?scope=$scope&kind=pdf")->assertOk()->assertJsonCount(0, 'media');
    $this->getJson($this->base.'?scope=unclassified&folder_id='.$folder)->assertUnprocessable();
})->with(['picker', 'studio']);

test('renombrar un archivo valida el basename y admite doscientos caracteres', function () {
    $media = MediaAsset::factory()->for($this->owner)->create();
    ($this->action)('attach', ['media_id' => $media->uuid])->assertOk();
    foreach (['informe/2026.pdf', 'a\\b', "a\x01b", str_repeat('a', 201)] as $name) {
        ($this->action)('rename_media', ['name' => $name, 'media_id' => $media->uuid])->assertUnprocessable();
        expect(fn () => app(ResourceLibrary::class)->change($this->owner, $this->brand, ['action' => 'rename_media', 'name' => $name, 'media_id' => $media->uuid]))->toThrow(ValidationException::class);
    }
    ($this->action)('rename_media', ['name' => str_repeat('a', 200), 'media_id' => $media->uuid])->assertOk();
});

test('la carpeta normaliza los espacios al entrar por servicio', function () {
    app(ResourceLibrary::class)->change($this->owner, $this->brand, ['action' => 'create_folder', 'name' => ' Fotos ']);
    $this->assertDatabaseHas('resource_folders', ['name' => 'Fotos']);
});

test('picker pagina por vínculo reciente aunque el medio sea antiguo', function () {
    $files = MediaAsset::factory()->for($this->owner)->count(2)->create();
    foreach ($files->reverse() as $file) {
        ($this->action)('attach', ['media_id' => $file->uuid])->assertOk();
    }
    $url = $this->base.'?scope=picker&limit=1';
    $cursor = $this->getJson($url)->assertJsonPath('media.0.id', $files[0]->uuid)->json('next_cursor');
    $this->getJson($url.'&cursor='.$cursor)->assertJsonPath('media.0.id', $files[1]->uuid);
});

test('las reservas vacías caducan antes que los objetos transferidos', function () {
    Storage::fake('local');
    config(['filesystems.media' => 'local', 'media.reservation_ttl_hours' => 3]);
    $uploads = app(MediaUploadService::class);
    $make = fn () => $uploads->initiate($this->owner, 'foto.png', 'image/png', 20)['asset'];
    $empty = $make();
    $written = $make();
    Storage::disk('local')->put($written->path, str_repeat('x', 20));
    $this->travel(2)->hours();
    expect($uploads->pruneAbandoned(24))->toBe(0);
    $this->travel(2)->hours();
    expect($uploads->pruneAbandoned(24))->toBe(1)->and($empty->fresh())->toBeNull()->and($written->fresh())->not->toBeNull();
});

test('el tipo fijo del selector no cuenta como filtro y la carpeta elegida acota la búsqueda', function ($scope, $kind) {
    $folders = [($this->folder)('Primera'), ($this->folder)('Segunda')];
    $ids = [];
    foreach ($folders as $folder) {
        foreach ([$kind, 'video'] as $type) {
            $asset = MediaAsset::factory()->for($this->owner)->create(['kind' => $type, 'original_name' => 'Prueba']);
            StudioAsset::create(['brand_id' => $this->brand->id, 'media_asset_id' => $asset->id]);
            ($this->action)('move_media', ['media_id' => $asset->uuid, 'parent_id' => $folder])->assertOk();
            if ($type === $kind) {
                $ids[] = $asset->uuid;
            }
        }
    }
    $url = $this->base."?scope=$scope&folder_id=$folders[0]";
    $this->getJson("$url&context_kind=$kind")->assertOk()->assertJsonCount(1, 'media')->assertJsonPath('media.0.id', $ids[0]);
    foreach (["context_kind=$kind&search=Prueba", "kind=$kind"] as $query) {
        expect(array_column($this->getJson("$url&$query")->assertOk()->json('media'), 'id'))->toBe([$ids[0]]);
        expect(array_column($this->getJson($this->base."?scope=$scope&$query")->assertOk()->json('media'), 'id'))->toEqualCanonicalizing($ids);
    }
})->with([['studio', 'audio'], ['picker', 'image']]);

test('complete es repetible para audio subido desde recursos', function () {
    Storage::fake('local');
    $bytes = file_get_contents(base_path('tests/Fixtures/audio/tone.wav'));
    $ticket = $this->postJson($this->base.'/uploads', ['name' => 'tono.wav', 'mime' => 'audio/wav', 'size' => strlen($bytes)])->assertCreated()->json();
    $this->call('PUT', $ticket['upload']['url'], [], [], [], [], $bytes)->assertOk();
    $this->postJson($ticket['complete_url'])->assertOk()->assertJsonPath('asset.status', 'listo');
});

test('complete recupera el audio de recursos tras un fallo transitorio del sondeo', function () {
    Storage::fake('local');
    $bytes = file_get_contents(base_path('tests/Fixtures/audio/tone.wav'));
    $ticket = $this->postJson($this->base.'/uploads', ['name' => 'tono.wav', 'mime' => 'audio/wav', 'size' => strlen($bytes)])->assertCreated()->json();
    $asset = MediaAsset::where('uuid', $ticket['id'])->firstOrFail();
    $binary = config('media.ffprobe');
    config(['media.ffprobe' => 'missing-native-probe']);
    $this->call('PUT', $ticket['upload']['url'], [], [], [], ['HTTP_ACCEPT' => 'application/json'], $bytes)
        ->assertServiceUnavailable()->assertJsonPath('message', 'El motor de audio no está disponible; conserva el archivo y vuelve a intentarlo.');
    $this->postJson($ticket['complete_url'])->assertServiceUnavailable();
    expect($asset->fresh()->status)->toBe(MediaAsset::STATUS_PENDING);
    Storage::disk('local')->assertExists($asset->path);
    config(['media.ffprobe' => $binary]);
    expect($asset->fresh()->import_state)->toBe(['resource_upload' => true]);
    $this->postJson($ticket['complete_url'])->assertOk()->assertJsonPath('asset.status', 'listo');
});

test('la migración de datos admite publicaciones anteriores a post_target_media', function () {
    $file = MediaAsset::factory()->for($this->owner)->create();
    $post = Post::factory()->for($this->brand)->for($this->owner)->create();
    $post->media()->attach($file->id, ['position' => 0]);
    Schema::rename('post_target_media', 'later_post_target_media');
    try {
        app(ResourceBackfill::class)->run();
        expect(StudioAsset::ownedBy($this->owner)->sole()->media_asset_id)->toBe($file->id);
    } finally {
        Schema::rename('later_post_target_media', 'post_target_media');
    }
});

test('limpiar reservas conserva el archivo confirmado después de seleccionar el lote', function () {
    Storage::fake('local');
    $uploads = app(MediaUploadService::class);
    $asset = $uploads->initiate($this->owner, 'foto.png', 'image/png', 20)['asset'];
    $this->travel(4)->hours();
    $confirmed = false;
    DB::listen(function ($query) use ($asset, &$confirmed) {
        if (! $confirmed && str_contains($query->sql, 'select * from "media_assets"') && str_contains($query->sql, 'studio_av') && str_contains($query->sql, 'limit 100')) {
            $confirmed = true;
            DB::table('media_assets')->where('id', $asset->id)->update(['status' => 'listo', 'size' => 20]);
        }
    });
    expect($uploads->pruneAbandoned(24))->toBe(0)->and($confirmed)->toBeTrue()->and($asset->fresh()?->status)->toBe('listo');
});

test('las carpetas y subidas rechazan separadores y controles', function ($name, $upload) {
    $response = $upload ? $this->postJson($this->base.'/uploads', ['name' => $name, 'mime' => 'image/png', 'size' => 5])
        : ($this->action)('create_folder', ['name' => $name]);
    $response->assertUnprocessable()->assertJsonValidationErrors('name');
})->with(['a/b', 'a\\b', "a\x01b"])->with([true, false]);

test('el exceso de tamaño identifica el tipo de archivo', function ($kind, $mime, $noun) {
    config(["media.max_bytes.$kind" => 1]);
    $this->postJson($this->base.'/uploads', ['name' => 'prueba', 'mime' => $mime, 'size' => 2])
        ->assertUnprocessable()->assertJsonPath('errors.size.0', 'El fichero supera el tamaño máximo permitido para '.$noun.': 1 B.');
})->with([['audio', 'audio/wav', 'audio'], ['pdf', 'application/pdf', 'PDF']]);

test('la reserva vacía predeterminada supera la vigencia del ticket con margen', function () {
    expect(config('media.reservation_ttl_hours') * 60)->toBeGreaterThanOrEqual(config('media.upload_url_ttl') + 60);
});

test('la transferencia local renueva la reserva antes de escribir', function () {
    $disk = Storage::fake('local');
    $uploads = app(MediaUploadService::class);
    $asset = $uploads->initiate($this->owner, 'foto.png', 'image/png', 20)['asset'];
    $this->travel(2)->hours();
    $observed = Mockery::mock($disk);
    $observed->shouldReceive('writeStream')->once()->andReturnUsing(function () use ($uploads, $asset) {
        $this->travel(2)->hours();
        expect($uploads->pruneAbandoned(24))->toBe(0)->and($asset->fresh())->not->toBeNull();
        throw new RuntimeException('transferencia interrumpida');
    });
    Storage::set('local', $observed);
    expect(fn () => $uploads->receiveLocal($asset, fopen('php://temp', 'r+b')))->toThrow(RuntimeException::class, 'transferencia interrumpida');
});

// N-SG-15: la cuota se reserva con el tamaño declarado, así que no se escribe más que eso (y un byte para detectar el exceso).
test('la transferencia local corta la copia en el tamaño declarado y rechaza el exceso', function () {
    $disk = Storage::fake('local');
    $asset = app(MediaUploadService::class)->initiate($this->owner, 'foto.png', 'image/png', 1000)['asset'];
    $written = null;
    $observed = Mockery::mock($disk)->makePartial();
    $observed->shouldReceive('writeStream')->once()->andReturnUsing(function (string $path, $stream) use ($disk, &$written) {
        $disk->writeStream($path, $stream);
        $written = $disk->size($path);

        return true;
    });
    Storage::set('local', $observed);

    $this->call('PUT', '/media/'.$asset->uuid.'/upload', server: ['CONTENT_TYPE' => 'image/png'], content: str_repeat('x', 300_000))
        ->assertOk()->assertJsonPath('asset.status', MediaAsset::STATUS_INVALID)->assertJsonPath('asset.error', 'El fichero pesa mas de lo declarado al iniciar la subida.');
    expect($written)->toBe(1001);
    $disk->assertMissing($asset->path);
});

test('la poda conserva el objeto de disco incierto y sigue con las reservas posteriores', function () {
    Storage::fake('local');
    $uploads = app(MediaUploadService::class);
    $first = $uploads->initiate($this->owner, 'a.png', 'image/png', 20)['asset'];
    $first->update(['disk' => 'disco-ausente']);
    $second = $uploads->initiate($this->owner, 'b.png', 'image/png', 20)['asset'];
    $this->travel(4)->hours();
    Log::spy();
    expect($uploads->pruneAbandoned(24))->toBe(1)->and($first->fresh())->not->toBeNull()->and($second->fresh())->toBeNull();
    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $context['media_id'] === $first->id && $context['exception'] === InvalidArgumentException::class)->once();
});

test('los refrescos internos reciben el árbol y la cuota sin repetir la auditoría', function () {
    $this->getJson($this->base)->assertOk();
    $this->getJson($this->base, ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertJsonStructure(['folders', 'quota']);
    expect(DB::table('audit_logs')->where('action', 'list_resource_folders')->count())->toBe(1);
});

test('un PUT local que llega después de la poda no vuelve a escribir el archivo liberado', function () {
    $disk = Storage::fake('local');
    $uploads = app(MediaUploadService::class);
    $asset = $uploads->initiate($this->owner, 'a.png', 'image/png', 20)['asset'];
    $this->travel(4)->hours();
    expect($uploads->pruneAbandoned(24))->toBe(1);
    $observed = Mockery::mock($disk);
    $observed->shouldNotReceive('writeStream');
    Storage::set('local', $observed);
    $stream = fopen('php://temp', 'w+b');
    try {
        expect(fn () => $uploads->receiveLocal($asset, $stream))->toThrow(ModelNotFoundException::class);
        $disk->assertMissing($asset->path);
    } finally {
        fclose($stream);
    }
});

test('el panel del Estudio pagina solo imagen vídeo y audio de la carpeta', function () {
    $folder = ($this->folder)('Campaña');
    foreach (['image', 'video', 'audio', 'pdf'] as $kind) {
        $asset = MediaAsset::factory()->for($this->owner)->create(['kind' => $kind]);
        ($this->action)('attach', ['media_id' => $asset->uuid, 'parent_id' => $folder])->assertOk();
    }
    $url = $this->base.'?scope=studio&folder_id='.$folder;
    $this->getJson($url)->assertOk()->assertJsonCount(3, 'media')->assertJsonStructure(['folders', 'next_cursor']);
    $this->getJson($url.'&kind=audio')->assertOk()->assertJsonCount(1, 'media')->assertJsonPath('media.0.kind', 'audio');
    $this->getJson($this->base.'?scope=picker&folder_id='.$folder)->assertOk()->assertJsonCount(2, 'media');
});

test('las rutas web antiguas de biblioteca desaparecen', function () {
    foreach (['studio.assets.index', 'studio.audio.index', 'studio.audio.show', 'studio.audio.store', 'studio.audio.upload', 'studio.audio.complete'] as $name) {
        expect(Route::has($name))->toBeFalse();
    }
});
