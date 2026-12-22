<?php

use App\Models\Brand;
use App\Models\Studio\StudioFont;
use App\Models\User;
use App\Services\MediaUploadService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\Support\McpClient;

uses(McpClient::class);

// N-SG-08: cada subida lanza un proceso que ocupa un worker. Se limita el ritmo, el número por marca y el espacio. El sondeo se simula.

beforeEach(function () {
    Storage::fake('local');
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->actingAs($this->user);
    Process::fake(function ($process) {
        file_put_contents($process->command[4], 'wOF2'.str_repeat('x', 996));

        return Process::result(json_encode(['ok' => true, 'family' => 'Space Grotesk', 'style' => 'normal', 'weight' => 400]));
    });
    $this->upload = fn () => $this->post('/brands/'.$this->brand->uuid.'/studio/fonts', ['file' => UploadedFile::fake()->createWithContent('a.ttf', "\x00\x01\x00\x00".str_repeat('a', 60))], ['Accept' => 'application/json']);
    $this->stored = fn (array $data = []) => StudioFont::create($data + ['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'name' => 'Previa', 'family' => 'Previa', 'style' => 'normal', 'weight' => 400,
        'format' => 'woff2', 'mime' => 'font/woff2', 'size' => 500, 'sha256' => str_repeat('a', 64), 'source_sha256' => str_repeat('b', 64), 'disk' => 'local', 'path' => 'studio-fonts/previa.woff2', 'status' => 'ready']);
});

test('el ritmo de subida de tipografías es uno solo para la web, la API y MCP', function () {
    config(['rate_limits.studio_fonts' => 2]);
    ($this->upload)()->assertCreated();
    ($this->upload)()->assertCreated();
    ($this->upload)()->assertTooManyRequests();

    $token = $this->user->createToken('api', ['designs:read', 'designs:write'])->plainTextToken;
    $this->withToken($token)->post('/api/v1/brands/'.$this->brand->uuid.'/design-fonts', ['file' => UploadedFile::fake()->createWithContent('a.ttf', "\x00\x01\x00\x00".str_repeat('a', 60))], ['Accept' => 'application/json'])->assertTooManyRequests();
    [$isError, $message] = $this->callTool($this->mcpKey($this->user), 'manage_studio_font', ['brand_id' => $this->brand->uuid, 'action' => 'upload', 'file_base64' => base64_encode("\x00\x01\x00\x00".str_repeat('a', 60))]);
    expect($isError)->toBeTrue()->and($message)->toContain('Demasiadas peticiones');
    Process::assertRanTimes(fn () => true, 2);
});

test('una marca admite un máximo de tipografías, archivadas incluidas, y se avisa antes de procesar el archivo', function () {
    config(['studio.fonts.max_per_brand' => 1]);
    ($this->stored)(['archived_at' => now()]);

    ($this->upload)()->assertUnprocessable()->assertJsonPath('errors.file.0', 'Esta marca ya tiene 1 tipografías, el máximo. Elimina alguna que no uses, también entre las archivadas.');
    Process::assertNothingRan();
    expect(StudioFont::count())->toBe(1);
});

test('las tipografías cuentan en la cuota de almacenamiento y no pueden superarla', function () {
    ($this->stored)();
    expect(app(MediaUploadService::class)->quota($this->user)['used'])->toBe(500);

    config(['media.quota_bytes' => 1499]);
    ($this->upload)()->assertUnprocessable()->assertJsonValidationErrors(['file' => 'La cuota de']);
    expect(StudioFont::count())->toBe(1)->and(Storage::disk('local')->allFiles('studio-fonts'))->toBe([]);

    config(['media.quota_bytes' => 1500]);
    ($this->upload)()->assertCreated();
    expect(app(MediaUploadService::class)->quota($this->user)['used'])->toBe(1500);

    ($this->upload)()->assertUnprocessable();
    Process::assertRanTimes(fn () => true, 2); // sin espacio libre ni se procesa
});
