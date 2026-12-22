<?php

use App\Jobs\Studio\RenderStudioDesign;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\Studio\Design;
use App\Models\Studio\DesignComment;
use App\Models\Studio\DesignExport;
use App\Models\Studio\DesignLink;
use App\Models\Studio\DesignRevision;
use App\Models\Studio\DesignShare;
use App\Models\Studio\StudioAsset;
use App\Models\Studio\StudioAvWorkspace;
use App\Models\Studio\StudioBulkItem;
use App\Models\Studio\StudioBulkRun;
use App\Models\User;
use App\Services\Studio\Bulk\BulkProcessor;
use App\Services\Studio\StudioAvCleanup;
use App\Services\Studio\StudioAvLifecycle;
use App\Services\Studio\StudioRenderer;
use App\Services\Studio\StudioService;
use App\Services\Studio\StudioThumbnails;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\McpClient;

require_once __DIR__.'/../../Support/StudioBulkFixtures.php';

uses(McpClient::class);

/** SB-12: eliminar para siempre un diseño de la papelera del Estudio. */
beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->photo = bulkPhoto($this->user, $this->brand, 'foto.jpg');
    $this->document = ['schema_version' => 1, 'width' => 100, 'height' => 80, 'pages' => [['id' => 'one', 'duration' => 1, 'background' => '#ffffff', 'elements' => [
        ['id' => 'foto', 'type' => 'image', 'asset_id' => $this->photo->uuid, 'x' => 0, 'y' => 0, 'width' => 50, 'height' => 50]]]]];
    $this->design = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Folleto', 'document' => $this->document]);
    $this->export = fn (array $attributes = []) => DesignExport::create($attributes + ['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'design_id' => $this->design->id,
        'revision' => 1, 'format' => 'png', 'pages' => ['one'], 'options' => ['scale' => 1, 'quality' => 0.94, 'transparent' => false], 'status' => 'pending']);
    $this->remove = fn (?Design $design = null) => $this->actingAs($this->user)->deleteJson(route('studio.designs.force-destroy', $design ?? $this->design));
});

test('elimina documento, revisiones, enlaces, comentarios, exportaciones, miniatura y descargas, y conserva Recursos y publicaciones', function () {
    app(StudioService::class)->update($this->user, $this->design, ['revision' => 1, 'name' => 'Folleto 2', 'document' => $this->document]);
    $guest = User::factory()->create();
    DesignShare::query()->create(['design_id' => $this->design->id, 'owner_id' => $this->user->id, 'user_id' => $guest->id, 'role' => 'editor']);
    DesignLink::query()->create(['design_id' => $this->design->id, 'user_id' => $this->user->id, 'token_hash' => hash('sha256', 'enlace'), 'role' => 'reader']);
    DesignComment::query()->create(['design_id' => $this->design->id, 'author_id' => $this->user->id, 'author_name' => 'Ana', 'revision' => 1, 'body' => 'Hola']);
    $export = ($this->export)(['status' => 'ready', 'disk' => 'local', 'media_ids' => [$this->photo->uuid]]);
    $download = 'studio-exports/'.$this->user->id.'/'.$export->id.'/'.Str::uuid().'/page-001.png';
    Storage::disk('local')->put($download, 'png');
    $export->update(['path' => $download]);
    $thumbnail = 'studio-thumbnails/'.$this->user->id.'/'.$this->design->id.'-r2.jpg';
    Storage::disk('local')->put($thumbnail, 'jpg');
    DB::table('studio_designs')->where('id', $this->design->id)->update(['thumbnail_path' => $thumbnail, 'thumbnail_revision' => 2]);
    $post = Post::factory()->for($this->user)->for($this->brand)->create();
    $post->media()->attach($this->photo->id, ['position' => 0]);
    DB::table('posts')->where('id', $post->id)->update(['design_export_id' => $export->id]);
    $other = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Otro', 'document' => $this->document]);
    $this->design->fresh()->delete();

    ($this->remove)()->assertOk()->assertExactJson(['deleted' => true]);

    foreach (['studio_design_revisions', 'studio_design_shares', 'studio_design_links', 'studio_design_comments', 'studio_design_exports', 'studio_design_resources'] as $table) {
        expect(DB::table($table)->where('design_id', $this->design->id)->count())->toBe(0, $table);
    }
    expect(Design::withoutUserScope()->withTrashed()->find($this->design->id))->toBeNull();
    Storage::disk('local')->assertMissing($thumbnail)->assertMissing($download);
    // Lo que no es del diseño sigue: el archivo, su vínculo con la marca, la publicación con su adjunto y los demás diseños.
    expect(MediaAsset::query()->whereKey($this->photo->id)->exists())->toBeTrue()
        ->and(StudioAsset::query()->where('media_asset_id', $this->photo->id)->exists())->toBeTrue()
        ->and($post->fresh()->media()->pluck('media_assets.id')->all())->toBe([$this->photo->id])
        ->and(DB::table('posts')->where('id', $post->id)->value('design_export_id'))->toBeNull()
        ->and($other->fresh())->not->toBeNull()->and($other->revisions()->count())->toBe(1);
    Storage::disk($this->photo->disk)->assertExists($this->photo->path);
    ($this->remove)()->assertNotFound();
});

test('solo se elimina desde la papelera y solo su propietario', function () {
    ($this->remove)()->assertConflict()->assertJsonPath('message', 'El diseño no está en la papelera. Muévelo a la papelera antes de eliminarlo para siempre.');

    $guest = User::factory()->create();
    DesignShare::query()->create(['design_id' => $this->design->id, 'owner_id' => $this->user->id, 'user_id' => $guest->id, 'role' => 'editor']);
    $this->actingAs($guest)->deleteJson(route('studio.designs.force-destroy', $this->design))->assertNotFound();
    $this->design->delete();
    $this->actingAs($guest)->deleteJson(route('studio.designs.force-destroy', $this->design))->assertNotFound();
    $this->actingAs(User::factory()->create())->deleteJson(route('studio.designs.force-destroy', $this->design))->assertNotFound();

    expect(Design::withoutUserScope()->onlyTrashed()->whereKey($this->design->id)->exists())->toBeTrue()
        ->and(DesignRevision::withoutUserScope()->where('design_id', $this->design->id)->exists())->toBeTrue();
});

test('la API elimina con designs:write y exige lo mismo que la web', function () {
    $url = '/api/v1/designs/'.$this->design->uuid.'/permanent';
    $this->withToken($this->mcpKey($this->user, ['designs:write']))->deleteJson($url)->assertConflict();
    $this->design->delete();
    app('auth')->forgetGuards();
    $this->withToken($this->mcpKey($this->user, ['designs:read']))->deleteJson($url)->assertForbidden();
    app('auth')->forgetGuards();
    $this->withToken($this->mcpKey(User::factory()->create(), ['*']))->deleteJson($url)->assertNotFound();
    app('auth')->forgetGuards();
    $this->withToken($this->mcpKey($this->user, ['designs:write']))->deleteJson($url)->assertOk()->assertExactJson(['deleted' => true]);
    expect(Design::withoutUserScope()->withTrashed()->whereKey($this->design->id)->exists())->toBeFalse();
});

test('el MCP no borra nada sin confirm: true ni fuera de la papelera', function () {
    $key = $this->mcpKey($this->user, ['designs:write']);
    $call = fn (array $extra = []) => $this->callTool($key, 'manage_design', ['action' => 'delete_forever', 'design_id' => $this->design->uuid] + $extra);

    [$error, $message] = $call(['confirm' => true]);
    expect($error)->toBeTrue()->and($message)->toContain('409: El diseño no está en la papelera.');
    $this->design->delete();
    foreach ([[], ['confirm' => false], ['confirm' => 'true']] as $extra) {
        [$error, $message] = $call($extra);
        expect($error)->toBeTrue()->and($message)->toContain('confirm debe ser true')->toContain('No se ha borrado nada.');
    }
    expect(Design::withoutUserScope()->onlyTrashed()->whereKey($this->design->id)->exists())->toBeTrue();

    [$error, $result] = $call(['confirm' => true]);
    expect($error)->toBeFalse()->and($result)->toBe(['id' => $this->design->uuid, 'deleted' => true])
        ->and(Design::withoutUserScope()->withTrashed()->whereKey($this->design->id)->exists())->toBeFalse();
});

test('una imagen que se estaba exportando al eliminar el diseño no deja archivos ni avisos', function (string $moment) {
    $export = ($this->export)();
    $removed = false;
    $remove = function () use (&$removed): void {
        if (! $removed) {
            $removed = true;
            $this->design->delete();
            ($this->remove)()->assertOk();
        }
    };
    Process::fake(function ($process) use ($moment, $remove) {
        $image = imagecreatetruecolor(100, 80);
        imagepng($image, $process->command[2].DIRECTORY_SEPARATOR.'page-001.png');
        imagedestroy($image);
        if ($moment === 'dibujando') {
            $remove();
        }

        return Process::result(output: '{"files":[{"name":"page-001.png","mime":"image/png"}]}');
    });
    MediaAsset::updated(fn (MediaAsset $media) => $moment === 'guardando' && $media->isReady() ? $remove() : null);

    (new RenderStudioDesign($export->id))->handle(app(StudioRenderer::class));

    expect($removed)->toBeTrue()->and(MediaAsset::query()->pluck('id')->all())->toBe([$this->photo->id])
        ->and(Storage::disk('local')->allFiles('studio-exports'))->toBe([])
        ->and($this->user->notifications()->count())->toBe(0);
})->with(['dibujando', 'guardando']);

test('un vídeo en curso se cancela y su espacio de trabajo queda para la limpieza', function () {
    $document = ['schema_version' => 2, 'width' => 100, 'height' => 80, 'timeline' => ['fps' => 12, 'audio_tracks' => []],
        'pages' => [['id' => 'one', 'duration' => 2, 'background' => '#ffffff', 'elements' => []]]];
    $this->design = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Vídeo', 'document' => $document]);
    $export = app(StudioAvLifecycle::class)->initialize($this->user, ($this->export)(['format' => 'mp4']));
    $workspace = StudioAvWorkspace::withoutUserScope()->where('export_id', $export->id)->sole();
    $this->design->delete();

    ($this->remove)()->assertOk();

    expect(DesignExport::withoutUserScope()->whereKey($export->id)->exists())->toBeFalse();
    $this->travel(10)->minutes();
    expect(app(StudioAvCleanup::class)->orphan($workspace->id))->toBeTrue()->and($workspace->fresh())->toBeNull();
});

test('un lote sigue con su copia del diseño de origen, y la fila que pierde su diseño falla con el motivo y se puede reintentar', function () {
    $this->actingAs($this->user);
    $original = bulkPhoto($this->user, $this->brand, 'original.jpg', 100, 100);
    bulkPhoto($this->user, $this->brand, 'uno.jpg');
    bulkPhoto($this->user, $this->brand, 'dos.jpg');
    $source = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Oferta', 'document' => bulkDocument($original->uuid)]);
    $run = StudioBulkRun::query()->where('uuid', $this->postJson(route('studio.bulk.store', $source), ['request_key' => 'lote', 'name' => 'Lote',
        'source' => ['columns' => ['Título', 'Precio', 'Foto'], 'rows' => [['Pan', '1', 'uno.jpg'], ['Leche', '2', 'dos.jpg']]],
        'mapping' => ['slots' => [['slot' => 'text:titulo', 'column' => 'Título'], ['slot' => 'field:precio', 'column' => 'Precio'], ['slot' => 'image:foto', 'column' => 'Foto']], 'name_column' => 'Título'],
    ])->assertCreated()->json('run.id'))->sole();
    $source->delete();
    ($this->remove)($source)->assertOk();

    app(BulkProcessor::class)->advance($run->id);
    $item = StudioBulkItem::query()->where('run_id', $run->id)->orderBy('position')->first();
    expect($run->fresh()->design_id)->toBeNull()->and($item->status)->toBe('exporting');
    $generated = Design::query()->findOrFail($item->design_id);
    $generated->delete();
    ($this->remove)($generated)->assertOk();

    fakeBulkRenderer();
    finishBulk($run);
    expect($item->fresh())->status->toBe('failed')->design_id->toBeNull()->error->toContain('se canceló o se borró')
        ->and($run->items()->where('position', 2)->value('status'))->toBe('ready');
    $this->postJson(route('studio.bulk.retry', $run))->assertSuccessful();
    finishBulk($run->fresh());
    expect($item->fresh())->status->toBe('ready')->design_id->not->toBeNull();
});

test('retirar el acceso al original sigue alcanzando a las copias de una copia eliminada', function () {
    $guest = User::factory()->create();
    $this->actingAs($this->user)->postJson(route('studio.shares.store', $this->design), ['email' => $guest->email, 'role' => 'editor'])->assertSuccessful();
    $copy = app(StudioService::class)->saveCopy($guest, $this->design, []);
    $copyOfCopy = app(StudioService::class)->saveCopy($guest, $copy, []);
    $copy->delete();
    ($this->remove)($copy)->assertOk();
    expect($copyOfCopy->fresh()->copied_from_id)->toBe($this->design->id);

    $share = DesignShare::query()->where('design_id', $this->design->id)->sole();
    $this->actingAs($this->user)->deleteJson(route('studio.shares.destroy', [$this->design, $share->uuid]))->assertSuccessful();
    expect(DesignShare::query()->where('user_id', $guest->id)->count())->toBe(0);
});

test('una miniatura que se estaba dibujando al eliminar el diseño no deja su archivo', function () {
    config(['studio.thumbnails.enabled' => true]);
    Process::fake(function ($process) {
        $image = imagecreatetruecolor(100, 80);
        imagejpeg($image, $process->command[2].DIRECTORY_SEPARATOR.'page-001.jpg');
        imagedestroy($image);
        $this->design->delete();
        ($this->remove)()->assertOk();

        return Process::result(output: '{"files":[{"name":"page-001.jpg","mime":"image/jpeg"}]}');
    });

    app(StudioThumbnails::class)->generate($this->design->id);

    expect(Storage::disk('local')->allFiles('studio-thumbnails'))->toBe([]);
});
