<?php

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\DesignExport;
use App\Models\Studio\DesignRevision;
use App\Models\Studio\StudioAvWorkspace;
use App\Models\User;
use App\Services\Studio\StudioExports;
use App\Services\Studio\StudioService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\McpClient;

uses(McpClient::class);

const EXPIRED_NOTICE = 'La descarga ha caducado. Vuelve a exportar el diseño para obtener el archivo.';
const IN_LIBRARY_NOTICE = 'La descarga ha caducado. El archivo sigue en Recursos.';

/** N-RE-25: los ficheros de descarga de `studio-exports` caducan sin romper ninguna descarga ofrecida. */
beforeEach(function () {
    Storage::fake('local');
    config(['studio.export.files_days' => 30]);
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->design = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Folleto', 'document' => [
        'schema_version' => 1, 'width' => 100, 'height' => 80, 'pages' => [['id' => 'one', 'duration' => 1, 'background' => '#ffffff', 'elements' => []]]]]);
    /** Exportación con su carpeta, tal como la deja el renderizador; `$days` es su antigüedad. */
    $this->export = function (float $days = 0, array $attributes = [], ?string $folder = null): DesignExport {
        $export = DesignExport::create($attributes + ['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'design_id' => $this->design->id,
            'revision' => 1, 'format' => 'pdf', 'pages' => ['one'], 'status' => 'ready', 'disk' => 'local']);
        $path = 'studio-exports/'.$this->user->id.'/'.$export->id.'/'.($folder ?? Str::uuid()).'/page-001.pdf';
        Storage::disk('local')->put($path, '%PDF-1.7');
        ($this->age)(dirname($path), $days);
        DesignExport::withoutUserScope()->whereKey($export->id)->toBase()->update(['path' => $export->status === 'ready' ? $path : null, 'ready_at' => now()->subMinutes((int) ($days * 1440))]);

        return $export->refresh()->forceFill(['folder' => dirname($path)])->syncOriginal();
    };
    $this->age = function (string $folder, float $days): void {
        $time = now()->subMinutes((int) ($days * 1440))->getTimestamp();
        foreach (Storage::disk('local')->allFiles($folder) as $file) {
            touch(Storage::disk('local')->path($file), $time);
        }
        touch(Storage::disk('local')->path($folder), $time);
    };
    /** Guarda otra revisión del diseño; la explícita no sustituye a la anterior. */
    $this->save = function (string $background, bool $autosave = false): int {
        $current = $this->design->fresh();
        $document = $current->document;
        $document['pages'][0]['background'] = $background;

        return app(StudioService::class)->update($this->user, $current, ['revision' => $current->revision, 'name' => 'Folleto', 'document' => $document, 'autosave' => $autosave])->fresh()->revision;
    };
    $this->prune = fn () => $this->artisan('studio:prune-exports')->assertSuccessful();
    $this->pruneRevisions = fn () => $this->artisan('model:prune', ['--model' => [DesignRevision::class]])->assertSuccessful();
    $this->present = fn (DesignExport $export) => app(StudioExports::class)->present($this->user, $export->fresh());
});

test('la purga borra el archivo caducado, conserva la exportación y explica por qué no se descarga', function () {
    [$old, $recent] = [($this->export)(31), ($this->export)(29)];
    $this->artisan('studio:prune-exports')->assertSuccessful();

    Storage::disk('local')->assertMissing($old->path);
    Storage::disk('local')->assertExists($recent->path);
    expect(($this->present)($old))->toMatchArray(['status' => 'ready', 'download_url' => null, 'download_notice' => EXPIRED_NOTICE])
        ->and(($this->present)($old)['download_expires_at'])->toBeNull()
        ->and(($this->present)($recent))->download_url->not->toBeNull()->download_notice->toBeNull()
        ->download_expires_at->toJson()->toBe($recent->ready_at->addDays(30)->toJson());

    // El mismo motivo en la API y en el MCP.
    $key = $this->mcpKey($this->user, ['designs:read', 'designs:export']);
    $this->withToken($key)->getJson("/api/v1/design-exports/{$old->uuid}")->assertOk()->assertJsonPath('download_notice', EXPIRED_NOTICE);
    [, $result] = $this->callTool($key, 'manage_design_export', ['action' => 'get', 'export_id' => $old->uuid]);
    expect(json_encode($result, JSON_UNESCAPED_UNICODE))->toContain(EXPIRED_NOTICE);
    $expiresAt = $recent->ready_at->addDays(30)->toJson();
    $this->withToken($key)->getJson("/api/v1/design-exports/{$recent->uuid}")->assertOk()->assertJsonPath('download_expires_at', $expiresAt);
    [, $result] = $this->callTool($key, 'manage_design_export', ['action' => 'get', 'export_id' => $recent->uuid]);
    expect(json_encode($result))->toContain($expiresAt);
});

test('un enlace entregado justo antes de caducar sigue funcionando hasta que vence', function () {
    $export = ($this->export)(30 - 1 / 1440);
    $url = ($this->present)($export)['download_url'];
    $this->travel(5)->minutes();
    $this->artisan('studio:prune-exports')->assertSuccessful();

    expect(($this->present)($export))->download_url->toBeNull()->download_notice->toBe(EXPIRED_NOTICE);
    $this->get($url)->assertOk()->assertDownload();
    $this->travel(70)->minutes();
    $this->artisan('studio:prune-exports')->assertSuccessful();
    Storage::disk('local')->assertMissing($export->path);
});

test('un enlace firmado de un archivo ya borrado responde 410 con el motivo', function () {
    $export = ($this->export)(0);
    $url = ($this->present)($export)['download_url'];
    DesignExport::withoutUserScope()->whereKey($export->id)->update(['path' => null, 'file_expired_at' => now()]);

    $this->get($url)->assertStatus(410)->assertSee(EXPIRED_NOTICE);
    $this->getJson($url)->assertStatus(410)->assertJsonPath('message', EXPIRED_NOTICE);
});

test('se limpian las carpetas sin dueño y se respetan los trabajos en curso', function () {
    $disk = Storage::disk('local');
    $running = ($this->export)(0, ['status' => 'processing']);
    $orphan = 'studio-exports/'.$this->user->id.'/999999/'.Str::uuid();
    $fresh = 'studio-exports/'.$this->user->id.'/999999/'.Str::uuid();
    foreach ([$orphan => 2, $fresh => 0] as $folder => $days) {
        $disk->put($folder.'/page-001.png', 'x');
        ($this->age)($folder, $days);
    }
    $disk->put('studio-exports/ajeno/nota.txt', 'x');
    $this->artisan('studio:prune-exports')->assertSuccessful();

    expect($disk->directoryExists($orphan))->toBeFalse()->and($disk->directoryExists($fresh))->toBeTrue()
        ->and($disk->directoryExists($running->folder))->toBeTrue();
    $disk->assertExists('studio-exports/ajeno/nota.txt');
});

test('un vídeo caducado libera también su espacio de trabajo; el de uno en curso no se toca', function () {
    $workspace = fn (DesignExport $export, string $uuid) => StudioAvWorkspace::forceCreate(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'export_id' => $export->id,
        'uuid' => $uuid, 'fingerprint' => str_repeat('a', 64), 'media_reserved_bytes' => 0, 'active_until' => now()->subDay()]);
    $video = ($this->export)(31, ['format' => 'mp4'], $done = (string) Str::uuid());
    $pending = ($this->export)(31, ['format' => 'mp4', 'status' => 'processing'], $active = (string) Str::uuid());
    $workspace($video, $done);
    $workspace($pending, $active);
    $this->artisan('studio:prune-exports')->assertSuccessful();

    expect(StudioAvWorkspace::withoutUserScope()->pluck('uuid')->all())->toBe([$active])
        ->and(Storage::disk('local')->directoryExists($video->folder))->toBeFalse()
        ->and(Storage::disk('local')->directoryExists($pending->folder))->toBeTrue();
});

test('con 0 días los archivos no caducan', function () {
    config(['studio.export.files_days' => 0]);
    $export = ($this->export)(400);
    $this->artisan('studio:prune-exports')->assertSuccessful();

    Storage::disk('local')->assertExists($export->path);
    expect(($this->present)($export))->download_url->not->toBeNull()->download_notice->toBeNull()->download_expires_at->toBeNull();
});

test('no caduca la única copia de un archivo que ya no se puede volver a exportar', function (string $loss) {
    $export = ($this->export)(400);
    match ($loss) {
        'diseño archivado' => app(StudioService::class)->archive($this->user, $this->design),
        'revisión podada' => DesignRevision::withoutUserScope()->where('design_id', $this->design->id)->delete(),
    };
    ($this->prune)();

    Storage::disk('local')->assertExists($export->path);
    expect(($this->present)($export))->download_url->not->toBeNull()->download_notice->toBeNull()->download_expires_at->toBeNull();
})->with(['diseño archivado', 'revisión podada']);

test('una imagen que sigue en la biblioteca caduca aunque su revisión ya no exista, y el aviso dice dónde está', function () {
    $media = MediaAsset::factory()->count(2)->for($this->user)->create();
    $whole = ($this->export)(31, ['format' => 'png', 'media_ids' => $media->pluck('uuid')->all()]);
    $partial = ($this->export)(31, ['format' => 'png', 'media_ids' => [$media[0]->uuid, MediaAsset::factory()->for($this->user)->create()->uuid]]);
    MediaAsset::withoutUserScope()->latest('id')->first()->delete();
    DesignRevision::withoutUserScope()->where('design_id', $this->design->id)->delete();
    ($this->prune)();

    Storage::disk('local')->assertMissing($whole->path);
    Storage::disk('local')->assertExists($partial->path);
    expect(($this->present)($whole)['download_notice'])->toBe(IN_LIBRARY_NOTICE)
        ->and(($this->present)($partial))->download_url->not->toBeNull()->download_notice->toBeNull();
});

test('la poda del historial conserva la revisión de una descarga ya borrada', function (bool $autosave) {
    config(['retention.design_revisions.keep_last' => 1, 'retention.design_revisions.daily_days' => 0]);
    $revision = ($this->save)('#111111', $autosave);
    $purged = ($this->export)(31, ['revision' => $revision]);
    ($this->prune)();
    Storage::disk('local')->assertMissing($purged->path);
    ($this->save)('#222222', $autosave);
    ($this->save)('#333333', $autosave);
    ($this->save)('#444444', $autosave);
    $this->travel(1)->days();
    ($this->pruneRevisions)();

    expect(DesignRevision::withoutUserScope()->where('design_id', $this->design->id)->pluck('revision'))->toContain($revision)->not->toContain(1);
})->with(['guardado' => false, 'autoguardado' => true]);

test('la poda del historial conserva la revisión si a la biblioteca le falta alguno de los archivos', function () {
    config(['retention.design_revisions.keep_last' => 1, 'retention.design_revisions.daily_days' => 0]);
    $media = MediaAsset::factory()->count(2)->for($this->user)->create();
    [$whole, $partial] = [($this->save)('#111111'), ($this->save)('#222222')];
    ($this->export)(31, ['format' => 'png', 'revision' => $whole, 'media_ids' => [$media[0]->uuid]]);
    ($this->export)(31, ['format' => 'png', 'revision' => $partial, 'media_ids' => $media->pluck('uuid')->all()]);
    $media[1]->delete();
    ($this->prune)();
    ($this->save)('#333333');
    ($this->save)('#444444');
    $this->travel(1)->days();
    ($this->pruneRevisions)();

    expect(DesignRevision::withoutUserScope()->where('design_id', $this->design->id)->pluck('revision'))->toContain($partial)->not->toContain($whole);
});

test('tocar la exportación no alarga su descarga', function () {
    $export = ($this->export)(31);
    $export->fresh()->forceFill(['options' => ['scale' => 2]])->save();

    expect(($this->present)($export))->download_url->toBeNull()->download_notice->toBe(EXPIRED_NOTICE);
});

test('una carpeta que no se puede borrar se registra y se cuenta como aplazada', function () {
    $export = ($this->export)(31);
    $disk = Storage::disk('local');
    $broken = Mockery::mock($disk)->makePartial();
    $broken->shouldReceive('deleteDirectory')->andReturnFalse();
    Storage::set('local', $broken);
    Log::spy();
    $this->artisan('studio:prune-exports')->expectsOutputToContain('Carpetas borradas: 0. Aplazadas: 1.')->assertSuccessful();

    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $message === 'studio.export_folder_not_deleted' && $context['folder'] === $export->folder)->once();
});

test('la purga está programada a diario', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'studio:prune-exports'));
    expect($event?->expression)->toBe('20 4 * * *')->and($event->withoutOverlapping)->toBeTrue();
});
