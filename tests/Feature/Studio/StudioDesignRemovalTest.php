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
use App\Models\Studio\StudioAvLease;
use App\Models\Studio\StudioAvWorkspace;
use App\Models\Studio\StudioBulkItem;
use App\Models\Studio\StudioBulkRun;
use App\Models\User;
use App\Services\Studio\Bulk\BulkProcessor;
use App\Services\Studio\StudioAvCleanup;
use App\Services\Studio\StudioAvLifecycle;
use App\Services\Studio\StudioPreviewFiles;
use App\Services\Studio\StudioRenderer;
use App\Services\Studio\StudioService;
use App\Services\Studio\StudioThumbnails;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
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

test('una exportación en curso al eliminar el diseño no deja archivos ni avisos', function (string $format, string $moment) {
    $export = ($this->export)(['format' => $format]);
    $removed = false;
    $remove = function () use (&$removed): void {
        if (! $removed) {
            $removed = true;
            $this->design->delete();
            ($this->remove)()->assertOk();
        }
    };
    Process::fake(function ($process) use ($format, $moment, $remove) {
        if ($moment === 'dibujando') {
            $remove();
        }
        // El borrado se llevó la carpeta y Chromium termina de escribir después: solo la fila que falta lo delata.
        File::ensureDirectoryExists($process->command[2]);
        $file = $process->command[2].DIRECTORY_SEPARATOR.'page-001.'.$format;
        $format === 'png' ? imagepng(imagecreatetruecolor(100, 80), $file) : file_put_contents($file, '%PDF');

        return Process::result(output: json_encode(['files' => [['name' => 'page-001.'.$format, 'mime' => $format === 'png' ? 'image/png' : 'application/pdf']]]));
    });
    MediaAsset::updated(fn (MediaAsset $media) => $moment === 'guardando' && $media->isReady() ? $remove() : null);

    (new RenderStudioDesign($export->id))->handle(app(StudioRenderer::class));

    expect($removed)->toBeTrue()->and(MediaAsset::query()->pluck('id')->all())->toBe([$this->photo->id])
        ->and(Storage::disk('local')->allFiles('studio-exports'))->toBe([])
        ->and($this->user->notifications()->count())->toBe(0);
})->with([['png', 'dibujando'], ['png', 'guardando'], ['pdf', 'dibujando']]);

test('un vídeo en curso se cancela y su espacio de trabajo queda para la limpieza', function () {
    $document = ['schema_version' => 2, 'width' => 100, 'height' => 80, 'timeline' => ['fps' => 12, 'audio_tracks' => []],
        'pages' => [['id' => 'one', 'duration' => 2, 'background' => '#ffffff', 'elements' => []]]];
    $this->design = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Vídeo', 'document' => $document]);
    $export = app(StudioAvLifecycle::class)->initialize($this->user, ($this->export)(['format' => 'mp4']));
    $workspace = StudioAvWorkspace::withoutUserScope()->where('export_id', $export->id)->sole();
    // El proceso nativo está trabajando: tiene su turno y su manifiesto, y se detiene al ver el fichero `.cancel`.
    $state = $export->fresh()->render_state;
    $lease = StudioAvLease::query()->forceCreate(['id' => (string) Str::uuid(), 'workspace_id' => $workspace->id, 'generation' => $state['generation'],
        'phase' => 'plan', 'item' => 0, 'category' => 'none', 'status' => 'running', 'expires_at' => now()->addMinutes(3)]);
    $export->forceFill(['status' => 'processing', 'render_state' => ['lease' => $lease->id] + $state])->save();
    $signal = 'studio-exports/'.$this->user->id.'/'.$export->id.'/'.$workspace->uuid.'/work/'.$lease->id;
    Storage::disk('local')->put($signal.'.json', '{}');
    $this->design->delete();

    ($this->remove)()->assertOk();

    Storage::disk('local')->assertExists($signal.'.cancel');
    expect(DesignExport::withoutUserScope()->whereKey($export->id)->exists())->toBeFalse()
        ->and($lease->fresh()->status)->toBe('abandoned');
    Storage::disk('local')->delete([$signal.'.json', $signal.'.cancel']);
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

test('eliminar un diseño retira a sus invitados también de las copias que sacaron de él', function () {
    [$guest, $other] = User::factory()->count(2)->create();
    foreach ([$guest, $other] as $person) {
        $this->actingAs($this->user)->postJson(route('studio.shares.store', $this->design), ['email' => $person->email, 'role' => 'editor'])->assertSuccessful();
    }
    $copy = app(StudioService::class)->saveCopy($guest, $this->design, []);
    $nested = app(StudioService::class)->saveCopy($guest, $copy, []);
    $foreign = app(StudioService::class)->saveCopy($other, $this->design, []);
    $unrelated = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Aparte', 'document' => $this->document]);
    DesignShare::query()->create(['design_id' => $unrelated->id, 'owner_id' => $this->user->id, 'user_id' => $guest->id, 'role' => 'editor']);

    // Eliminar una copia alcanza a lo que salió de ella y deja el resto.
    $copy->delete();
    ($this->remove)($copy)->assertOk();
    $this->actingAs($guest)->getJson(route('studio.designs.edit', $nested))->assertNotFound();
    expect(DesignShare::query()->orderBy('design_id')->pluck('user_id', 'design_id')->all())->toHaveKeys([$this->design->id, $foreign->id, $unrelated->id])->toHaveCount(3);

    $again = app(StudioService::class)->saveCopy($guest, $this->design, []);
    $again->delete(); // también las archivadas: restaurarla no devuelve el acceso
    $this->design->delete();
    ($this->remove)()->assertOk();

    expect(DesignShare::query()->pluck('design_id')->all())->toBe([$unrelated->id])
        ->and(Design::withoutUserScope()->withTrashed()->whereKey([$nested->id, $foreign->id, $again->id])->count())->toBe(3);
});

test('eliminar un diseño borra sus vistas previas y no las de otros', function () {
    $files = app(StudioPreviewFiles::class);
    $keep = function (int $designId) use ($files): string {
        Storage::disk('local')->put($source = $files->folder($this->user).'/page-001.jpg', 'jpg');

        return $files->keep($this->user->id, $designId, $source);
    };
    $own = [$keep($this->design->id), $keep($this->design->id)];
    $others = [$keep($this->design->id + 1), $keep((int) ($this->design->id.'0'))];
    $this->design->delete();

    ($this->remove)()->assertOk();

    Storage::disk('local')->assertMissing($own)->assertExists($others);
});

test('una miniatura que el disco no deja borrar queda en el registro y la recoge la limpieza', function () {
    $disk = Storage::disk('local');
    $thumbnail = 'studio-thumbnails/'.$this->user->id.'/'.$this->design->id.'-r1.jpg';
    $kept = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Otro', 'document' => $this->document]);
    $current = 'studio-thumbnails/'.$this->user->id.'/'.$kept->id.'-r2.jpg';
    $replaced = 'studio-thumbnails/'.$this->user->id.'/'.$kept->id.'-r1.jpg';
    $unsaved = 'studio-thumbnails/'.$this->user->id.'/'.app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Sin miniatura', 'document' => $this->document])->id.'-r1.jpg';
    foreach ([$thumbnail, $current, $replaced, $unsaved] as $file) {
        $disk->put($file, 'jpg');
    }
    DB::table('studio_designs')->where('id', $this->design->id)->update(['thumbnail_path' => $thumbnail]);
    DB::table('studio_designs')->where('id', $kept->id)->update(['thumbnail_path' => $current]);
    $this->design->delete();
    $log = Log::spy();
    $broken = Mockery::mock($disk);
    $broken->shouldReceive('delete')->andReturnFalse();
    Storage::set('local', $broken);
    ($this->remove)()->assertOk();
    Storage::set('local', $disk);
    $log->shouldHaveReceived('warning')->once()->with('studio.removal_files_left', ['design' => $this->design->id, 'paths' => [$thumbnail]]);

    $this->artisan('studio:prune-previews')->assertSuccessful();
    $disk->assertExists([$thumbnail, $current, $replaced, $unsaved]); // puede ser de un trabajo que aún no ha guardado su ruta
    $this->travel(2)->hours();
    $this->artisan('studio:prune-previews')->assertSuccessful();
    $disk->assertMissing([$thumbnail, $replaced, $unsaved])->assertExists($current);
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
