<?php

use App\Jobs\Studio\RenderStudioThumbnail;
use App\Models\Brand;
use App\Models\Studio\Design;
use App\Models\Studio\StudioFont;
use App\Models\User;
use App\Services\Studio\StudioFonts;
use App\Services\Studio\StudioService;
use App\Services\Studio\StudioThumbnails;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

// T-35: miniatura por diseno. Se genera bajo demanda al listar (cola `studio`), se cachea por revision y se invalida al editar.

beforeEach(function () {
    config(['studio.thumbnails.enabled' => true]);
    Storage::fake('local');
    Cache::flush();
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->document = ['schema_version' => 1, 'width' => 1000, 'height' => 500, 'pages' => [
        ['id' => 'page_one', 'name' => 'Uno', 'background' => '#ffffff', 'duration' => 5, 'elements' => []],
        ['id' => 'page_two', 'name' => 'Dos', 'background' => '#000000', 'duration' => 5, 'elements' => []],
    ]];
    Queue::fake();
    $this->design = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Con miniatura', 'document' => $this->document]);
});

function thumbRender(): void
{
    Process::fake(function ($process) {
        $input = json_decode($process->input, true);
        expect($input['format'])->toBe('jpeg')->and($input['pageIds'])->toBe(['page_one'])->and($input['scale'])->toBe(0.48)->and($input['transparent'])->toBeFalse();
        $image = imagecreatetruecolor(480, 240);
        imagejpeg($image, $process->command[2].DIRECTORY_SEPARATOR.'page-001.jpg');
        imagedestroy($image);

        return Process::result(output: '{"files":[{"name":"page-001.jpg","mime":"image/jpeg"}]}');
    });
}

test('Miniaturas: listar un diseno sin miniatura la encola una vez y muestra el hueco, no una URL', function () {
    $rows = app(StudioThumbnails::class)->decorate($this->user, [['id' => $this->design->uuid, 'revision' => 1, 'deleted_at' => null]]);
    expect($rows[0]['thumbnail_url'])->toBeNull();
    // Una avalancha de miniaturas no retrasa las exportaciones estáticas ni la IA.
    Queue::assertPushed(RenderStudioThumbnail::class, fn ($job) => $job->designId === $this->design->id && $job->queue === 'studio');

    app(StudioThumbnails::class)->decorate($this->user, [['id' => $this->design->uuid, 'revision' => 1, 'deleted_at' => null]]);
    Queue::assertPushed(RenderStudioThumbnail::class, 1); // el trabajo es unico por diseno: otra visita no lo duplica

    // La papelera y las miniaturas desactivadas no encolan nada.
    config(['studio.thumbnails.enabled' => false]);
    Queue::fake();
    app(StudioThumbnails::class)->decorate($this->user, [['id' => $this->design->uuid, 'revision' => 1, 'deleted_at' => null]]);
    Queue::assertNothingPushed();
});

test('Miniaturas: el job renderiza solo la primera pagina reducida, la guarda por revision y la sirve firmada', function () {
    thumbRender();

    (new RenderStudioThumbnail($this->design->id))->handle(app(StudioThumbnails::class));

    $design = Design::withoutUserScope()->findOrFail($this->design->id);
    expect($design->thumbnail_revision)->toBe(1)->and($design->thumbnail_path)->toBe('studio-thumbnails/'.$this->user->id.'/'.$design->id.'-r1.jpg');
    expect(Storage::disk('local')->exists($design->thumbnail_path))->toBeTrue()->and(Storage::disk('local')->allDirectories('studio-previews/'.$this->user->id))->toBe([]);
    Process::assertRan(fn ($process) => str_contains(str_replace('\\', '/', $process->command[2]), '/studio-previews/'.$this->user->id.'/'));
    expect(Storage::disk('local')->directoryExists('studio-exports'))->toBeFalse();
    Process::assertRanTimes(fn () => true, 1);
    // Generar la miniatura no cuenta como editar: ni cambia la revision ni la fecha de modificacion.
    expect($design->revision)->toBe(1)->and($design->updated_at->equalTo($this->design->updated_at))->toBeTrue();

    $rows = app(StudioThumbnails::class)->decorate($this->user, [['id' => $design->uuid, 'revision' => 1, 'deleted_at' => null]]);
    expect($rows[0]['thumbnail_url'])->toContain('/studio/thumbnails/'.$design->uuid.'/'.$this->user->uuid);
    Queue::assertNothingPushed();
    $this->actingAs($this->user)->get($rows[0]['thumbnail_url'])->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
    // Sin firma, o con otro usuario como propietario, no se sirve.
    $this->get('/studio/thumbnails/'.$design->uuid.'/'.$this->user->uuid)->assertForbidden();
});

test('Miniaturas: si el archivo ya no está en el disco, el siguiente listado la vuelve a pedir', function () {
    thumbRender();
    (new RenderStudioThumbnail($this->design->id))->handle(app(StudioThumbnails::class));
    $list = fn () => app(StudioThumbnails::class)->decorate($this->user, [['id' => $this->design->uuid, 'revision' => 1, 'deleted_at' => null]])[0];
    $url = $list()['thumbnail_url'];
    Storage::disk('local')->deleteDirectory(StudioThumbnails::ROOT);

    $this->actingAs($this->user)->get($url)->assertNotFound();
    expect($list())->toMatchArray(['thumbnail_url' => null, 'thumbnail_status' => 'pending']);
    Queue::assertPushed(RenderStudioThumbnail::class, 1);

    (new RenderStudioThumbnail($this->design->id))->handle(app(StudioThumbnails::class));
    $this->get($list()['thumbnail_url'])->assertOk();
});

test('Miniaturas: editar el diseno invalida la miniatura, se vuelve a encolar y la anterior se borra al regenerar', function () {
    thumbRender();
    (new RenderStudioThumbnail($this->design->id))->handle(app(StudioThumbnails::class));
    $first = Design::withoutUserScope()->findOrFail($this->design->id)->thumbnail_path;

    $changed = $this->document;
    $changed['pages'][0]['background'] = '#ff0000';
    $edited = app(StudioService::class)->update($this->user, $this->design, ['name' => 'Con miniatura', 'document' => $changed, 'revision' => 1, 'autosave' => true]);
    expect($edited->revision)->toBe(2);
    // La edicion (autoguardado incluido) no renderiza nada: solo deja la miniatura caducada.
    Process::assertRanTimes(fn () => true, 1); // solo la de la primera miniatura
    Queue::assertNothingPushed();

    $rows = app(StudioThumbnails::class)->decorate($this->user, [['id' => $edited->uuid, 'revision' => 2, 'deleted_at' => null]]);
    expect($rows[0]['thumbnail_url'])->toBeNull();
    Queue::assertPushed(RenderStudioThumbnail::class, 1);

    thumbRender();
    (new RenderStudioThumbnail($edited->id))->handle(app(StudioThumbnails::class));
    $design = Design::withoutUserScope()->findOrFail($edited->id);
    expect($design->thumbnail_revision)->toBe(2)->and($design->thumbnail_path)->toEndWith('-r2.jpg');
    expect(Storage::disk('local')->exists($first))->toBeFalse()->and(Storage::disk('local')->exists($design->thumbnail_path))->toBeTrue();
});

test('Miniaturas: los cambios del catálogo invalidan la imagen y la URL de la misma revisión', function () {
    thumbRender();
    $thumbnails = app(StudioThumbnails::class);
    $url = fn () => $thumbnails->decorate($this->user, [['id' => $this->design->uuid, 'revision' => 1]])[0]['thumbnail_url'];
    $thumbnails->generate($this->design->id);
    $first = $url();
    expect($first)->not->toBeNull();

    $font = StudioFont::create(['brand_id' => $this->brand->id, 'user_id' => $this->user->id, 'family' => 'Atlas', 'name' => 'Atlas',
        'weight' => 400, 'style' => 'normal', 'mime' => 'font/woff2', 'format' => 'woff2', 'size' => 20,
        'sha256' => str_repeat('a', 64), 'source_sha256' => str_repeat('a', 64), 'disk' => 'local', 'path' => 'fixture.woff2']);
    expect($url())->toBeNull();
    $thumbnails->generate($this->design->id);
    $second = $url();
    expect($second)->not->toBeNull()->not->toBe($first);

    app(StudioFonts::class)->archive($this->user, $this->brand, $font->id, true);
    expect($url())->toBeNull();
    $thumbnails->generate($this->design->id);
    expect($url())->not->toBeNull()->not->toBe($second);
    expect($this->design->refresh()->revision)->toBe(1);
});

test('Miniaturas: un render que falla no deja miniatura, no rompe el listado y no se reintenta de inmediato', function () {
    Process::fake(['*' => Process::result(exitCode: 1)]);
    (new RenderStudioThumbnail($this->design->id))->handle(app(StudioThumbnails::class));
    expect(Design::withoutUserScope()->findOrFail($this->design->id)->thumbnail_path)->toBeNull();

    // Tras un fallo la revision queda aplazada unos minutos: ni el job ni el listado vuelven a intentarlo de inmediato.
    (new RenderStudioThumbnail($this->design->id))->handle(app(StudioThumbnails::class));
    Process::assertRanTimes(fn () => true, 1);
    $rows = app(StudioThumbnails::class)->decorate($this->user, [['id' => $this->design->uuid, 'revision' => 1, 'deleted_at' => null]]);
    expect($rows[0]['thumbnail_url'])->toBeNull();
    Queue::assertNothingPushed();
});

test('Miniaturas: cada fila dice su estado (lista, pendiente, aplazada o apagada) para que el listado solo sondee lo pendiente', function () {
    $row = fn () => app(StudioThumbnails::class)->decorate($this->user, [['id' => $this->design->uuid, 'revision' => 1, 'deleted_at' => null]])[0]['thumbnail_status'];
    expect($row())->toBe('pending');

    Process::fake(['*' => Process::result(exitCode: 1)]);
    (new RenderStudioThumbnail($this->design->id))->handle(app(StudioThumbnails::class));
    expect($row())->toBe('failed');

    Cache::flush();
    thumbRender();
    (new RenderStudioThumbnail($this->design->id))->handle(app(StudioThumbnails::class));
    expect($row())->toBe('ready');

    config(['studio.thumbnails.enabled' => false]);
    $off = app(StudioThumbnails::class)->decorate($this->user, [['id' => $this->design->uuid, 'revision' => 2, 'deleted_at' => null], ['id' => $this->design->uuid, 'revision' => 3, 'deleted_at' => now()]]);
    expect(array_column($off, 'thumbnail_status'))->toBe(['off', 'off']);
});

test('Miniaturas: si el worker mata el job por tiempo, failed() aplaza la revision igual que un fallo normal', function () {
    $job = new RenderStudioThumbnail($this->design->id);
    $job->failed(new Exception('timeout'));

    Queue::fake();
    $rows = app(StudioThumbnails::class)->decorate($this->user, [['id' => $this->design->uuid, 'revision' => 1, 'deleted_at' => null]]);
    expect($rows[0]['thumbnail_status'])->toBe('failed');
    Queue::assertNothingPushed();
});

test('Miniaturas: al borrar la cuenta se borran sus miniaturas y sus exportaciones del disco', function () {
    $disk = Storage::disk('local');
    $disk->put('studio-thumbnails/'.$this->user->id.'/1-r1.jpg', 'x');
    $disk->put('studio-exports/'.$this->user->id.'/5/uuid/design.pptx', 'x');
    $disk->put('studio-previews/'.$this->user->id.'/vista.jpg', 'x');
    $other = User::factory()->create();
    $disk->put('studio-thumbnails/'.$other->id.'/1-r1.jpg', 'x');

    $this->user->delete();

    expect($disk->exists('studio-thumbnails/'.$this->user->id.'/1-r1.jpg'))->toBeFalse()->and($disk->exists('studio-exports/'.$this->user->id.'/5/uuid/design.pptx'))->toBeFalse()
        ->and($disk->exists('studio-previews/'.$this->user->id.'/vista.jpg'))->toBeFalse()
        ->and($disk->exists('studio-thumbnails/'.$other->id.'/1-r1.jpg'))->toBeTrue();
});

test('Miniaturas: el listado web trae la miniatura vigente y solo del propietario', function () {
    thumbRender();
    (new RenderStudioThumbnail($this->design->id))->handle(app(StudioThumbnails::class));

    $this->actingAs($this->user)->getJson(route('studio.index', ['brand_id' => $this->brand->uuid]))->assertOk()
        ->assertJsonPath('designs.designs.0.id', $this->design->uuid)
        ->assertJsonPath('designs.designs.0.thumbnail_url', fn ($url) => str_contains((string) $url, '/studio/thumbnails/'.$this->design->uuid.'/'.$this->user->uuid));
});
