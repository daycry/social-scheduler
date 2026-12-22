<?php

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\DesignExport;
use App\Models\User;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioService;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\Support\McpClient;

uses(McpClient::class);

beforeEach(function () {
    config(['queue.studio_connection' => 'sync']);
    Storage::fake('local');
    Storage::fake('exports');
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->key = $this->mcpKey($this->user, ['designs:read']);
    $this->design = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Vista exportada', 'document' => StudioDocument::blank()]);
    $this->makeExport = function (string $format, string $status = 'ready', bool $withFile = true): DesignExport {
        $path = "media/preview.$format";
        $disk = Storage::disk('exports');
        if ($withFile && in_array($format, ['png', 'jpeg', 'webp'], true)) {
            $disk->makeDirectory('media');
            $image = imagecreatetruecolor(600, 300);
            $write = 'image'.$format;
            $write($image, $disk->path($path));
        } elseif ($withFile) {
            $disk->put($path, 'archivo simulado');
        }
        $size = $withFile ? $disk->size($path) : 1;
        $asset = MediaAsset::factory()->for($this->user)->create([
            'disk' => 'exports', 'path' => $path, 'mime' => $format === 'mp4' ? 'video/mp4' : "image/$format",
            'kind' => $format === 'mp4' ? 'video' : 'image', 'width' => 600, 'height' => 300,
            'size' => $size, 'declared_size' => $size, 'duration' => $format === 'mp4' ? 5 : null,
        ]);

        return DesignExport::create([
            'user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'design_id' => $this->design->id,
            'revision' => 1, 'format' => $format, 'pages' => [$this->design->document['pages'][0]['id']], 'media_ids' => [$asset->uuid], 'status' => $status,
        ]);
    };
});

test('preview_design reescala el primer archivo de un export de imagen listo', function (string $format) {
    studioPreviewTestFfmpeg();
    $export = ($this->makeExport)($format);

    [$error, $message, $response] = $this->callTool($this->key, 'preview_design', ['export_id' => $export->uuid, 'max_side' => 120]);

    expect($error)->toBeFalse((string) $message);
    $response->assertJsonPath('result.content.0.type', 'image')->assertJsonPath('result.content.0.mimeType', 'image/webp');
    $info = getimagesizefromstring(base64_decode($response->json('result.content.0.data'), true));
    expect(array_slice($info, 0, 2))->toBe([120, 60])->and($info['mime'])->toBe('image/webp');
    // Queda solo la vista previa temporal, no la carpeta de trabajo con la copia del original.
    expect(Storage::disk('local')->allFiles())->toHaveCount(1)->and(Storage::disk('local')->directories('studio-previews/'.$this->user->id))->toBe([])
        ->and(Storage::disk('exports')->allFiles())->toBe(["media/preview.$format"]);
})->with(['png', 'jpeg', 'webp']);

test('preview_design busca un fotograma antes de abrir la entrada con el ffmpeg de media', function (string $format, array $timestamp, string $seconds) {
    $export = ($this->makeExport)($format);
    config(['media.ffmpeg' => 'ffmpeg-preview']);
    $temporary = null;
    Process::fake(function ($process) use ($seconds, &$temporary) {
        $command = $process->command;
        $input = $command[array_search('-i', $command, true) + 1];
        $output = $command[array_key_last($command)];
        $temporary = dirname($input);
        expect($command[0])->toBe('ffmpeg-preview')
            ->and(array_search('-ss', $command, true))->toBeInt()->toBeLessThan(array_search('-i', $command, true))
            ->and($command[array_search('-ss', $command, true) + 1])->toBe($seconds)
            ->and(array_search('-threads', $command, true))->toBeInt()->toBeLessThan(array_search('-i', $command, true))
            ->and($command[array_search('-threads', $command, true) + 1])->toBe('1')
            ->and($command[array_search('-frames:v', $command, true) + 1])->toBe('1')
            ->and($process->timeout)->toBeGreaterThan(0)->toBeLessThanOrEqual(30)
            ->and(file_get_contents($input))->toBe('archivo simulado')
            ->and(dirname($output))->toBe($temporary);
        imagejpeg(imagecreatetruecolor(120, 60), $output);

        return Process::result();
    });

    [$error, $message, $response] = $this->callTool($this->key, 'preview_design', ['export_id' => $export->uuid, 'max_side' => 120] + $timestamp);

    expect($error)->toBeFalse((string) $message);
    $response->assertJsonPath('result.content.0.type', 'image')->assertJsonPath('result.content.0.mimeType', 'image/jpeg');
    expect(array_slice(getimagesizefromstring(base64_decode($response->json('result.content.0.data'), true)), 0, 2))->toBe([120, 60]);
    expect($temporary)->not->toBeNull()->and(is_dir($temporary))->toBeFalse();
    expect(Storage::disk('exports')->allFiles())->toBe(["media/preview.$format"]);
    Process::assertRanTimes(fn () => true, 1);
})->with([['mp4', ['at_ms' => 1250], '1.250'], ['gif', ['at_ms' => 675], '0.675'], ['gif', [], '0.000']]);

test('preview_design usa directamente el archivo de un export en un disco local', function () {
    $export = ($this->makeExport)('mp4');
    $asset = MediaAsset::ownedBy($this->user)->where('uuid', $export->media_ids[0])->firstOrFail();
    $disk = Storage::disk('local');
    $disk->put($asset->path, 'archivo simulado');
    $asset->update(['disk' => 'local']);
    Process::fake(function ($process) use ($disk, $asset) {
        $command = $process->command;
        expect($command[array_search('-i', $command, true) + 1])->toBe($disk->path($asset->path));
        imagejpeg(imagecreatetruecolor(120, 60), $command[array_key_last($command)]);

        return Process::result();
    });

    [$error, $message] = $this->callTool($this->key, 'preview_design', ['export_id' => $export->uuid, 'max_side' => 120]);

    expect($error)->toBeFalse((string) $message)->and($disk->allFiles('media'))->toBe([$asset->path])
        ->and($disk->directories('studio-previews/'.$this->user->id))->toBe([]);
    Process::assertRanTimes(fn () => true, 1);
});

test('preview_design rechaza el instante al final o fuera de la duración registrada', function (int $atMs) {
    $export = ($this->makeExport)('mp4');
    Process::fake();

    [$error, $message] = $this->callTool($this->key, 'preview_design', ['export_id' => $export->uuid, 'at_ms' => $atMs]);

    expect($error)->toBeTrue()->and($message)->toContain('at_ms', 'anterior al final');
    Process::assertNothingRan();
})->with([5000, 5001]);

test('preview_design informa de la ausencia de fotograma aunque FFmpeg termine correctamente', function () {
    $export = ($this->makeExport)('gif');
    Process::fake(fn () => Process::result());

    [$error, $message] = $this->callTool($this->key, 'preview_design', ['export_id' => $export->uuid, 'at_ms' => 500]);

    expect($error)->toBeTrue()->and($message)->toContain('at_ms', 'No hay un fotograma');
    Process::assertRanTimes(fn () => true, 1);
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('preview_design reduce una imagen de más de 64 megapíxeles con FFmpeg real', function () {
    $ffmpeg = studioPreviewTestFfmpeg();
    $export = ($this->makeExport)('png', 'ready', false);
    $disk = Storage::disk('exports');
    $disk->makeDirectory('media');
    $path = $disk->path('media/preview.png');
    $fixture = Process::timeout(30)->run([
        $ffmpeg, '-nostdin', '-v', 'error', '-f', 'lavfi', '-i', 'color=red:s=8200x8000', '-frames:v', '1',
        '-threads', '1', '-update', '1', $path,
    ]);
    expect($fixture->successful())->toBeTrue($fixture->errorOutput());

    [$error, $message, $response] = $this->callTool($this->key, 'preview_design', ['export_id' => $export->uuid, 'max_side' => 120]);

    expect($error)->toBeFalse((string) $message);
    $response->assertJsonPath('result.content.0.mimeType', 'image/webp');
    $info = getimagesizefromstring(base64_decode($response->json('result.content.0.data'), true));
    expect(array_slice($info, 0, 2))->toBe([120, 117]);
});

test('preview_design devuelve el fotograma visible entre muestras y detecta el final con FFmpeg real', function (string $format) {
    $ffmpeg = studioPreviewTestFfmpeg();
    $export = ($this->makeExport)($format, 'ready', false);
    $disk = Storage::disk('exports');
    $disk->makeDirectory('media');
    $path = $disk->path("media/preview.$format");
    $fixture = Process::timeout(15)->run([
        $ffmpeg, '-nostdin', '-v', 'error', '-f', 'lavfi', '-i', 'color=red:s=64x32:r=1:d=1[r];color=blue:s=64x32:r=1:d=1[b];[r][b]concat=n=2:v=1:a=0',
        '-r', '1', '-threads', '1', ...($format === 'mp4' ? ['-c:v', 'libx264', '-g', '12', '-pix_fmt', 'yuv420p'] : []), $path,
    ]);
    expect($fixture->successful())->toBeTrue($fixture->errorOutput());

    foreach ([500 => [254, 0, 0], 1500 => [0, 0, 254]] as $atMs => $color) {
        [$error, $message, $response] = $this->callTool($this->key, 'preview_design', ['export_id' => $export->uuid, 'at_ms' => $atMs]);
        expect($error)->toBeFalse((string) $message);
        $image = imagecreatefromstring(base64_decode($response->json('result.content.0.data'), true));
        $pixel = imagecolorsforindex($image, imagecolorat($image, 10, 10));
        expect([$pixel['red'], $pixel['green'], $pixel['blue']])->toBeNearColor($color, 12);
    }

    [$error, $message] = $this->callTool($this->key, 'preview_design', ['export_id' => $export->uuid, 'at_ms' => 2000]);
    expect($error)->toBeTrue()->and($message)->toContain('No hay un fotograma');
})->with(['mp4', 'gif']);

function studioPreviewTestFfmpeg(): string
{
    $ffmpeg = config('media.ffmpeg');
    if (blank($ffmpeg) || ! Process::timeout(5)->run([$ffmpeg, '-version'])->successful()) {
        test()->markTestSkipped('FFmpeg no está disponible.');
    }

    return $ffmpeg;
}

test('preview_design oculta exports ajenos y explica estados o archivos no disponibles', function () {
    Process::fake();
    $pending = ($this->makeExport)('png', 'pending', false);
    $expired = ($this->makeExport)('jpeg', 'ready', false);

    [$notReady, $pendingMessage] = $this->callTool($this->key, 'preview_design', ['export_id' => $pending->uuid]);
    [$unavailable, $expiredMessage] = $this->callTool($this->key, 'preview_design', ['export_id' => $expired->uuid]);
    [$hidden, $foreign] = $this->callTool($this->mcpKey(User::factory()->create(), ['designs:read']), 'preview_design', ['export_id' => $expired->uuid]);
    [$missing, $absent] = $this->callTool($this->key, 'preview_design', ['export_id' => '01938900-0000-7000-8000-000000999999']);

    expect($notReady)->toBeTrue()->and($pendingMessage)->toContain('ready')
        ->and($unavailable)->toBeTrue()->and($expiredMessage)->toContain('ya no está disponible')
        ->and($hidden)->toBeTrue()->and($missing)->toBeTrue()->and($foreign)->toBe($absent)->toContain('no encontrada');
    Process::assertNothingRan();
});

test('preview_design informa del fallo de FFmpeg y limpia la copia local', function () {
    $export = ($this->makeExport)('mp4');
    $temporary = null;
    Process::fake(function ($process) use (&$temporary) {
        $temporary = dirname($process->command[array_key_last($process->command)]);

        return Process::result(errorOutput: 'detalle interno', exitCode: 1);
    });

    [$error, $message] = $this->callTool($this->key, 'preview_design', ['export_id' => $export->uuid]);

    expect($error)->toBeTrue()->and($message)->toContain('FFmpeg')->not->toContain('detalle interno');
    expect($temporary)->not->toBeNull()->and(is_dir($temporary))->toBeFalse();
    expect(Storage::disk('exports')->allFiles())->toBe(['media/preview.mp4']);
});
