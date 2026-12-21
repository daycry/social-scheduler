<?php

use App\Models\Brand;
use App\Models\Studio\DesignExport;
use App\Models\Studio\StudioAvWorkspace;
use App\Models\User;
use App\Services\Studio\StudioExports;
use App\Services\Studio\StudioService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\McpClient;

uses(McpClient::class);

const EXPIRED_NOTICE = 'El archivo de descarga ha caducado y ya no está disponible. Vuelve a exportar el diseño para descargarlo.';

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
        DesignExport::withoutUserScope()->whereKey($export->id)->toBase()->update(['path' => $export->status === 'ready' ? $path : null, 'updated_at' => now()->subMinutes((int) ($days * 1440))]);

        return $export->refresh()->forceFill(['folder' => dirname($path)])->syncOriginal();
    };
    $this->age = function (string $folder, float $days): void {
        $time = now()->subMinutes((int) ($days * 1440))->getTimestamp();
        foreach (Storage::disk('local')->allFiles($folder) as $file) {
            touch(Storage::disk('local')->path($file), $time);
        }
        touch(Storage::disk('local')->path($folder), $time);
    };
    $this->present = fn (DesignExport $export) => app(StudioExports::class)->present($this->user, $export->fresh());
});

test('la purga borra el archivo caducado, conserva la exportación y explica por qué no se descarga', function () {
    [$old, $recent] = [($this->export)(31), ($this->export)(29)];
    $this->artisan('studio:prune-exports')->assertSuccessful();

    Storage::disk('local')->assertMissing($old->path);
    Storage::disk('local')->assertExists($recent->path);
    expect(($this->present)($old))->toMatchArray(['status' => 'ready', 'download_url' => null, 'download_notice' => EXPIRED_NOTICE])
        ->and(($this->present)($recent))->download_url->not->toBeNull()->download_notice->toBeNull();

    // El mismo motivo en la API y en el MCP.
    $key = $this->mcpKey($this->user, ['designs:read', 'designs:export']);
    $this->withToken($key)->getJson("/api/v1/design-exports/{$old->uuid}")->assertOk()->assertJsonPath('download_notice', EXPIRED_NOTICE);
    [, $result] = $this->callTool($key, 'manage_design_export', ['action' => 'get', 'export_id' => $old->uuid]);
    expect(json_encode($result, JSON_UNESCAPED_UNICODE))->toContain(EXPIRED_NOTICE);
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
    expect(($this->present)($export))->download_url->not->toBeNull()->download_notice->toBeNull();
});

test('la purga está programada a diario', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'studio:prune-exports'));
    expect($event?->expression)->toBe('20 4 * * *')->and($event->withoutOverlapping)->toBeTrue();
});
