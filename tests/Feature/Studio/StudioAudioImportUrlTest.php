<?php

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use App\Services\Media\UrlGuard;
use App\Services\Studio\StudioAudio;
use App\Services\Studio\StudioAudioFiles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Support\McpClient;
use Tests\Support\StudioAudioR2;

uses(McpClient::class);

beforeEach(function () {
    Storage::fake('local');
    config(['filesystems.media' => 'local']);
    Http::preventStrayRequests();
    app()->instance(UrlGuard::class, new UrlGuard(fn (string $host) => $host === 'audio.example.test' ? ['93.184.216.34'] : []));
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->key = $this->mcpKey($this->user, ['designs:write']);
    $this->temporaries = glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'safe-remote-*');
});

afterEach(function () {
    expect(glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'safe-remote-*'))->toBe($this->temporaries);
});

test('Studio audio MCP rejects import when the user has two active URL imports', function () {
    Http::fake();
    $first = Cache::lock("studio.url-import.{$this->user->id}.0", 180);
    $second = Cache::lock("studio.url-import.{$this->user->id}.1", 180);
    expect($first->get())->toBeTrue()->and($second->get())->toBeTrue();

    try {
        [$error, $data] = $this->callTool($this->key, 'manage_studio_audio', [
            'action' => 'import_url', 'brand_id' => $this->brand->uuid, 'url' => 'https://audio.example.test/tone.wav',
        ]);
        expect($error)->toBeTrue()->and($data)->toContain('Ya tienes importaciones en curso; vuelve a intentarlo en unos segundos');
        Http::assertNothingSent();
    } finally {
        $second->release();
        $first->release();
    }
});

test('Studio audio MCP bounds the synchronous download to 30 seconds', function () {
    $options = null;
    Http::fake(function ($request, array $requestOptions) use (&$options) {
        $options = $requestOptions;

        return Http::response('', 404);
    });

    [$error, $data] = $this->callTool($this->key, 'manage_studio_audio', [
        'action' => 'import_url', 'brand_id' => $this->brand->uuid, 'url' => 'https://audio.example.test/tone.wav',
    ]);

    expect($error)->toBeTrue()->and($data)->toContain('404')
        ->and($options['timeout'])->toBeGreaterThan(0)->toBeLessThanOrEqual(30)
        ->and($options['connect_timeout'])->toBeLessThanOrEqual($options['timeout']);
});

test('Studio audio MCP rejects upload metadata on URL imports', function (array $metadata) {
    Http::fake();

    [$error, $data] = $this->callTool($this->key, 'manage_studio_audio', $metadata + [
        'action' => 'import_url', 'brand_id' => $this->brand->uuid, 'url' => 'https://audio.example.test/tone.wav',
    ]);

    expect($error)->toBeTrue()->and($data)->toContain('import_url no admite mime ni size');
    Http::assertNothingSent();
})->with([
    'mime' => [['mime' => 'audio/wav']],
    'size' => [['size' => 1024]],
    'explicit null' => [['mime' => null]],
]);

test('Studio audio preserves the import failure when deleting the failed upload also throws', function () {
    Exceptions::fake();
    $url = 'https://audio.example.test/tone.wav';
    Http::fake([$url => Http::response(file_get_contents(base_path('tests/Fixtures/audio/tone.wav')), 200, ['Content-Type' => 'audio/wav'])]);
    $original = ValidationException::withMessages(['audio' => ['Falló el guardado del audio.']]);
    $cleanup = new RuntimeException('Falló la limpieza del audio.');
    $this->partialMock(StudioAudioFiles::class, function ($files) use ($original, $cleanup) {
        $files->shouldReceive('stageImported')->once()->andThrow($original);
        $files->shouldReceive('deletePending')->once()->andThrow($cleanup);
    });

    expect(fn () => app(StudioAudio::class)->importFromUrl($this->user, $this->brand, $url))
        ->toThrow(ValidationException::class, $original->getMessage());
    Exceptions::assertReported(fn (RuntimeException $exception) => $exception === $cleanup);
});

test('Studio audio MCP imports native audio by URL as a ready brand resource', function (string $extension, string $codec, ?string $name, bool $genericMp4 = false) {
    $url = 'https://audio.example.test/tone.'.$extension;
    $bytes = file_get_contents(base_path('tests/Fixtures/audio/tone.'.$extension));
    if ($genericMp4) {
        $bytes = substr_replace($bytes, 'isom', 8, 4);
    }
    Http::fake([$url => Http::response($bytes, 200, ['Content-Type' => 'application/octet-stream'])]);
    $arguments = ['action' => 'import_url', 'url' => $url, 'brand' => $this->brand->name];
    if ($name !== null) {
        $arguments['name'] = $name;
    }

    [$error, $data] = $this->callTool($this->key, 'manage_studio_audio', $arguments);

    expect($error)->toBeFalse((string) (is_string($data) ? $data : ''))
        ->and($data['asset'])->toMatchArray(['kind' => 'audio', 'status' => MediaAsset::STATUS_READY,
            'audio_codec' => $codec, 'name' => $name ?? 'tone.'.$extension, 'size' => strlen($bytes)])
        ->and($data['asset']['duration'])->toBeGreaterThan(0.9);
    $asset = MediaAsset::withoutUserScope()->where('uuid', $data['asset']['id'])->firstOrFail();
    expect(StudioAsset::withoutUserScope()->sole()->brand_id)->toBe($this->brand->id)
        ->and(Storage::disk('local')->get($asset->path))->toBe($bytes)
        ->and(Storage::disk('local')->allFiles())->toBe([$asset->path]);
})->with([
    'MP3 with name' => ['mp3', 'mp3', 'Pista de marca'],
    'PCM WAV' => ['wav', 'pcm_s16le', null],
    'AAC M4A' => ['m4a', 'aac', null],
    'AAC with generic MP4 container' => ['m4a', 'aac', null, true],
]);

test('Studio audio MCP rejects invalid imports without leaving files or records', function (
    string $url, ?string $fixture, string $mime, array $limits, string $message, int $requests,
) {
    config($limits);
    $bytes = $fixture === null ? '<html>no audio</html>' : file_get_contents(base_path('tests/Fixtures/audio/'.$fixture));
    Http::fake(['audio.example.test/*' => Http::response($bytes, 200, ['Content-Type' => $mime])]);

    [$error, $data] = $this->callTool($this->key, 'manage_studio_audio', ['action' => 'import_url', 'brand_id' => $this->brand->uuid, 'url' => $url]);

    expect($error)->toBeTrue()->and($data)->toContain($message)
        ->and(MediaAsset::withoutUserScope()->count())->toBe(0)
        ->and(StudioAsset::withoutUserScope()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
    Http::assertSentCount($requests);
})->with([
    'private' => ['http://127.0.0.1/a.wav', null, 'audio/wav', [], 'no permitida', 0],
    'non-audio' => ['https://audio.example.test/a.wav', null, 'audio/wav', [], 'audio válido', 1],
    'codec' => ['https://audio.example.test/a.m4a', 'tone-alac.m4a', 'audio/mp4', [], 'códec no compatibles', 1],
    'duration' => ['https://audio.example.test/a.wav', 'tone.wav', 'audio/wav', ['media.audio_max_duration' => 0.5], 'duración', 1],
    'size' => ['https://audio.example.test/a.wav', 'tone.wav', 'audio/wav', ['media.max_bytes.audio' => 24], 'tamaño máximo', 1],
    'probe unavailable' => ['https://audio.example.test/a.wav', 'tone.wav', 'audio/wav', ['media.ffprobe' => 'missing-studio-url-probe'], 'motor de audio no está disponible', 1],
]);

test('Studio audio MCP verifies the write scope and brand before sending any request', function () {
    Http::fake();
    $other = Brand::factory()->for(User::factory()->create())->create();
    $read = $this->mcpKey($this->user, ['designs:read']);
    $args = ['action' => 'import_url', 'brand_id' => $this->brand->id, 'url' => 'https://audio.example.test/tone.wav'];

    [$missingScope, $scopeMessage] = $this->callTool($read, 'manage_studio_audio', $args);
    [$wrongBrand, $brandMessage] = $this->callTool($this->key, 'manage_studio_audio', array_replace($args, ['brand_id' => $other->uuid]));

    expect($missingScope)->toBeTrue()->and($scopeMessage)->toContain('designs:write')
        ->and($wrongBrand)->toBeTrue()->and($brandMessage)->toContain('Marca no encontrada')
        ->and(MediaAsset::withoutUserScope()->count())->toBe(0);
    Http::assertNothingSent();
});

test('Studio audio MCP uses a bounded server-side PUT for private R2 imports', function (bool $fail) {
    $remote = new StudioAudioR2;
    if ($fail) {
        $remote->fail['PutObject'] = 1;
    }
    $url = 'https://audio.example.test/tone.wav';
    $bytes = file_get_contents(base_path('tests/Fixtures/audio/tone.wav'));
    Http::fake([$url => Http::response($bytes, 200, ['Content-Type' => 'audio/wav'])]);

    [$error, $data] = $this->callTool($this->key, 'manage_studio_audio', ['action' => 'import_url', 'brand_id' => $this->brand->uuid, 'url' => $url]);

    $puts = collect($remote->calls)->where('name', 'PutObject');
    expect($error)->toBe($fail)->and($puts)->toHaveCount(1)
        ->and($puts->first()['args'])->toMatchArray(['@retries' => 0, '@http' => ['timeout' => 20, 'connect_timeout' => 5]]);
    if ($fail) {
        expect($data)->toContain('No se pudo guardar el audio')
            ->and(MediaAsset::withoutUserScope()->count())->toBe(0)
            ->and(StudioAsset::withoutUserScope()->count())->toBe(0)
            ->and($remote->objects->getArrayCopy())->toBe([]);

        return;
    }

    $asset = MediaAsset::withoutUserScope()->where('uuid', $data['asset']['id'])->firstOrFail();
    expect($data['asset'])->toMatchArray(['status' => MediaAsset::STATUS_READY, 'audio_codec' => 'pcm_s16le'])
        ->and($remote->objects->getArrayCopy())->toBe([$asset->path => $bytes]);
})->with(['ready' => false, 'storage failure' => true]);

test('la importación de audio rechaza el exceso de cuota sin crear medios', function () {
    config(['media.quota_bytes' => 100]);
    $url = 'https://audio.example.test/tone.wav';
    Http::fake([$url => Http::response(file_get_contents(base_path('tests/Fixtures/audio/tone.wav')), 200, ['Content-Type' => 'audio/wav'])]);
    [$error, $data] = $this->callTool($this->key, 'manage_studio_audio', ['action' => 'import_url', 'brand_id' => $this->brand->uuid, 'url' => $url]);
    expect($error)->toBeTrue()->and($data)->toContain('cuota')->and(MediaAsset::count())->toBe(0);
});
