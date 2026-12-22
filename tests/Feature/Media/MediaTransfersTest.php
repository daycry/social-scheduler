<?php

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\MediaUploadService;
use App\Services\Studio\StudioAudioProbeUnavailable;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\McpClient;

uses(McpClient::class);

beforeEach(function () {
    config(['filesystems.media' => 'local', 'services.mcp.per_minute_ip' => 100]);
    Storage::fake('local');
    Queue::fake();
    $this->owner = User::factory()->create();
    $this->brand = Brand::factory()->for($this->owner)->create();
    $this->key = $this->mcpKey($this->owner);
    $this->bytes = UploadedFile::fake()->image('foto.png')->getContent();
});

function transferInput(string $bytes): array
{
    return ['name' => 'Álbum "día".png', 'mime' => 'image/png', 'size' => strlen($bytes)];
}

function transferReady(User $owner, string $bytes, bool $video = false): MediaAsset
{
    $asset = ($video ? MediaAsset::factory()->video() : MediaAsset::factory())->for($owner)->create([
        'original_name' => 'Álbum "día"'.($video ? '.mp4' : '.png'), 'size' => strlen($bytes),
    ]);
    Storage::disk('local')->put($asset->path, $bytes);

    return $asset;
}

test('MCP y REST emiten el mismo enlace y el flujo MCP transfiere los bytes sin token', function () {
    $this->freezeSecond();
    $base = ['brand_id' => $this->brand->uuid];
    [$failed, $ticket] = $this->callTool($this->key, 'manage_resources', $base + ['action' => 'upload'] + transferInput($this->bytes));
    expect($failed)->toBeFalse();
    expect($ticket['upload'])->toMatchArray([
        'mode' => 'local', 'method' => 'PUT', 'headers' => ['Content-Type' => 'image/png'],
        'expires_at' => now()->addMinutes(config('media.upload_url_ttl'))->toIso8601String(),
    ]);
    $url = $ticket['upload']['url'];
    expect($url)->toMatch('~^https?://~')->toContain('/api/v1/transfers/');
    $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'image/png'], $this->bytes)
        ->assertOk()->assertJsonPath('asset.status', 'listo')->assertJsonMissingPath('asset.download_url')
        ->assertJsonMissingPath('asset.preview_url')->assertJsonMissingPath('asset.thumbnail_url');
    $this->call('PUT', $url, [], [], [], [], $this->bytes)->assertConflict();
    expect($this->callTool($this->key, 'manage_resources', ['action' => 'complete', 'media_id' => $ticket['id']])[0])->toBeFalse();
    expect($this->callTool($this->key, 'manage_resources', $base + $ticket['attach'])[0])->toBeFalse();

    [$failed, $link] = $this->callTool($this->key, 'download_media', ['media_id' => $ticket['id']]);
    expect($failed)->toBeFalse();
    expect($link)->toMatchArray([
        'id' => $ticket['id'], 'name' => 'Álbum "día".png', 'mime' => 'image/png', 'size' => strlen($this->bytes),
        'expires_at' => now()->addMinutes(config('media.download_link_minutes'))->toIso8601String(),
    ]);
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/media/'.$ticket['id'].'/download-link', ['Authorization' => 'Bearer '.$this->key])->assertOk()->assertExactJson($link);
    $file = $this->get($link['url'])->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Content-Security-Policy', "sandbox; default-src 'none'");
    expect($file->headers->get('Content-Disposition'))->toStartWith('attachment;')->toContain("filename*=utf-8''".rawurlencode($link['name']));
    ob_start();
    $file->baseResponse->sendContent();
    expect(ob_get_clean())->toBe($this->bytes);

    foreach (['upload_media', 'download_media'] as $action) {
        $this->assertDatabaseHas('audit_logs', ['user_id' => $this->owner->id, 'channel' => 'signed-url', 'action' => $action, 'outcome' => 'ok']);
    }
    expect(DB::table('audit_logs')->where('channel', 'signed-url')->pluck('detail')->implode(' '))->not->toContain('signature', 'http');
});

test('la descarga local admite rangos de vídeo', function () {
    $asset = transferReady($this->owner, '0123456789', video: true);
    $link = $this->getJson("/api/v1/media/$asset->uuid/download-link", ['Authorization' => 'Bearer '.$this->key])->assertOk()->json('url');
    $response = $this->get($link, ['Range' => 'bytes=2-5'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 2-5/10');
    ob_start();
    $response->baseResponse->sendContent();
    expect(ob_get_clean())->toBe('2345');
});

test('las firmas caducadas, alteradas y cruzadas se rechazan', function () {
    config(['media.upload_url_ttl' => 2, 'media.download_link_minutes' => 1]);
    $this->freezeSecond();
    $asset = transferReady($this->owner, $this->bytes);
    $download = $this->getJson("/api/v1/media/$asset->uuid/download-link", ['Authorization' => 'Bearer '.$this->key])->assertOk()->json('url');
    app('auth')->forgetGuards();
    $upload = $this->postJson("/api/v1/brands/{$this->brand->uuid}/resources/uploads", transferInput($this->bytes), [
        'Authorization' => 'Bearer '.$this->key,
    ])->assertCreated()->json('upload.url');

    $this->getJson(str_replace('/upload?', '/file?', $upload))->assertForbidden();
    $this->putJson(str_replace('/file?', '/upload?', $download))->assertForbidden();
    $this->getJson($download.'&extra=1')->assertForbidden()->assertJsonPath('message', 'El enlace ha caducado o no es válido. Pide uno nuevo.');
    $this->putJson($upload.'&extra=1')->assertForbidden()->assertJsonPath('message', 'El enlace ha caducado o no es válido. Pide uno nuevo.');
    $this->travel(3)->minutes();
    $this->getJson($download)->assertForbidden()->assertJsonPath('message', 'El enlace ha caducado o no es válido. Pide uno nuevo.');
    $this->putJson($upload)->assertForbidden()->assertJsonPath('message', 'El enlace ha caducado o no es válido. Pide uno nuevo.');
});

test('la descarga distingue estados pero no revela archivos ajenos', function () {
    $other = User::factory()->create();
    $foreign = transferReady($other, $this->bytes);
    $missing = (string) Str::uuid();
    $request = function (string $id) {
        app('auth')->forgetGuards();

        return $this->getJson("/api/v1/media/$id/download-link", ['Authorization' => 'Bearer '.$this->key]);
    };

    foreach ([$foreign->uuid, $missing] as $id) {
        $request($id)->assertNotFound()->assertJsonPath('message', 'Recurso no encontrado.');
        expect($this->callTool($this->key, 'download_media', ['media_id' => $id]))
            ->toMatchArray([true, '404: Recurso no encontrado.']);
    }
    $asset = MediaAsset::factory()->for($this->owner)->create(['status' => 'pendiente']);
    $request($asset->uuid)->assertConflict();
    expect($this->callTool($this->key, 'download_media', ['media_id' => $asset->uuid])[1])->toContain('pendiente');
    $asset->update(['status' => 'invalido', 'error' => 'El tipo no coincide.']);
    $request($asset->uuid)->assertUnprocessable()->assertJsonPath('message', 'El tipo no coincide.');
    expect($this->callTool($this->key, 'download_media', ['media_id' => $asset->uuid])[1])->toContain('El tipo no coincide.');
    $asset = transferReady($this->owner, $this->bytes);
    $link = $request($asset->uuid)->assertOk()->json('url');
    Storage::disk('local')->delete($asset->path);
    $request($asset->uuid)->assertNotFound();
    $this->getJson($link)->assertNotFound();
});

test('la descarga exige media:read en ambos canales', function () {
    $asset = transferReady($this->owner, $this->bytes);
    $key = $this->mcpKey($this->owner, ['media:write']);
    $this->getJson("/api/v1/media/$asset->uuid/download-link", ['Authorization' => 'Bearer '.$key])->assertForbidden()
        ->assertJsonPath('message', 'Falta el permiso media:read.');
    expect($this->callTool($key, 'download_media', ['media_id' => $asset->uuid])[1])->toContain('403', 'media:read');
});

test('el ticket y el cierre MCP exigen cada permiso y auditan la denegación', function (string $granted, string $missing) {
    $key = $this->mcpKey($this->owner, [$granted]);
    $this->postJson("/api/v1/brands/{$this->brand->uuid}/resources/uploads", transferInput($this->bytes), [
        'Authorization' => 'Bearer '.$key,
    ])->assertForbidden()->assertJsonPath('message', "Falta el permiso $missing.");
    foreach ([
        ['action' => 'upload'] + transferInput($this->bytes),
        ['action' => 'complete', 'media_id' => (string) Str::uuid()],
    ] as $input) {
        [$failed, $reason] = $this->callTool($key, 'manage_resources', $input + ['brand_id' => $this->brand->uuid]);
        expect($failed)->toBeTrue()->and($reason)->toContain('403', $missing);
    }
    foreach (['api', 'mcp'] as $channel) {
        $this->assertDatabaseHas('audit_logs', ['user_id' => $this->owner->id, 'channel' => $channel, 'outcome' => 'denied', 'detail' => "Falta el permiso $missing"]);
    }
})->with([['media:write', 'resources:upload'], ['resources:upload', 'media:write']]);

test('un enlace firmado comprueba el dueño aunque no haya sesión y vuelve a comprobar su correo', function () {
    $asset = transferReady($this->owner, $this->bytes);
    $another = User::factory()->create();
    $parameters = ['asset' => $asset->uuid, 'owner' => $another->uuid];
    $this->getJson(URL::temporarySignedRoute('api.transfers.download', now()->addMinute(), $parameters))->assertNotFound();

    $download = $this->getJson("/api/v1/media/$asset->uuid/download-link", ['Authorization' => 'Bearer '.$this->key])->assertOk()->json('url');
    app('auth')->forgetGuards();
    $upload = $this->postJson("/api/v1/brands/{$this->brand->uuid}/resources/uploads", transferInput($this->bytes), [
        'Authorization' => 'Bearer '.$this->key,
    ])->assertCreated()->json('upload.url');
    $this->owner->forceFill(['email_verified_at' => null])->save();
    $this->getJson($download)->assertForbidden();
    $this->putJson($upload)->assertForbidden();
    $this->owner->delete();
    $this->getJson($download)->assertNotFound();
    $this->putJson($upload)->assertNotFound();
});

test('la subida firmada rechaza el exceso de tamaño y el tipo falso con el motivo', function (bool $tooLarge) {
    $input = transferInput($this->bytes);
    $input['size'] = $tooLarge ? 5 : $input['size'];
    $ticket = $this->postJson("/api/v1/brands/{$this->brand->uuid}/resources/uploads", $input, [
        'Authorization' => 'Bearer '.$this->key,
    ])->assertCreated()->json();
    $response = $this->call('PUT', $ticket['upload']['url'], [], [], [], ['CONTENT_TYPE' => 'image/png'], $tooLarge ? $this->bytes : str_pad('no es un PNG', $input['size']));
    $response->assertUnprocessable()->assertJsonPath('asset.status', 'invalido')->assertJsonPath('message', $response->json('asset.error'));
    expect($response->json('message'))->toBeString()->not->toBeEmpty();
    if ($tooLarge) {
        expect($response->json('message'))->toContain('declarado');
    }
    expect($this->callTool($this->key, 'manage_resources', ['action' => 'complete', 'media_id' => $ticket['id']])[1])->toContain($response->json('message'));
    $asset = MediaAsset::ownedBy($this->owner)->where('uuid', $ticket['id'])->firstOrFail();
    Storage::disk('local')->assertMissing($asset->path);
})->with([true, false]);

test('dos recepciones intercaladas conservan los bytes validados de la ganadora', function () {
    $uploads = app(MediaUploadService::class);
    $winner = UploadedFile::fake()->image('otra.png', 20, 10)->getContent();
    $size = max(strlen($winner), strlen($this->bytes));
    $winner = str_pad($winner, $size, "\0");
    $asset = $uploads->initiate($this->owner, 'foto.png', 'image/png', $size)['asset'];
    $disk = Storage::disk('local');
    $mock = Mockery::mock($disk);
    $mock->shouldReceive('writeStream')->once()->andReturnUsing(function ($file, $stream) use ($disk, $uploads, $asset, $winner) {
        expect($uploads->receiveLocal(clone $asset, fopen('data://text/plain;base64,'.base64_encode($winner), 'rb'))->width)->toBe(20);

        return $disk->writeStream($file, $stream);
    })->ordered();
    $mock->shouldReceive('writeStream')->once()->andReturnUsing(fn ($file, $stream) => $disk->writeStream($file, $stream))->ordered();
    Storage::set('local', $mock);
    $stream = fopen('data://text/plain;base64,'.base64_encode(str_pad($this->bytes, $size, "\0")), 'rb');
    expect(fn () => $uploads->receiveLocal($asset, $stream))->toThrow(HttpException::class, 'La subida local ya ha terminado.');
    expect($disk->get($asset->path))->toBe($winner)->and($disk->allFiles(dirname($asset->path)))->toBe([$asset->path]);
});

test('la limpieza elimina temporales huérfanos de subidas locales', function () {
    $disk = Storage::disk('local');
    $asset = transferReady($this->owner, $this->bytes);
    $old = $asset->path.'.upload-'.Str::uuid().'.part';
    $fresh = $asset->path.'.upload-'.Str::uuid().'.part';
    $disk->put($old, 'temporal antiguo');
    $disk->put($fresh, 'temporal activo');
    touch($disk->path($old), now()->subHours(25)->getTimestamp());
    $this->artisan('app:media-prune')->assertSuccessful();
    $disk->assertMissing($old);
    $disk->assertExists([$asset->path, $fresh]);
});

test('MCP obtiene el enlace prefirmado de un archivo guardado en S3', function () {
    config(['media.download_link_minutes' => 7]);
    $disk = Mockery::mock(AwsS3V3Adapter::class);
    $asset = MediaAsset::factory()->for($this->owner)->create(['disk' => 'r2', 'original_name' => 'Álbum "día".png']);
    $disk->shouldReceive('exists')->with($asset->path)->andReturnTrue();
    $disk->shouldReceive('temporaryUrl')->once()->withArgs(fn ($path, $expiry, $options) => $path === $asset->path && $expiry->equalTo(now()->addMinutes(7))
        && str_contains($options['ResponseContentDisposition'], rawurlencode($asset->original_name))
    )->andReturn('https://bucket.example.test/enlace-temporal');
    Storage::set('r2', $disk);
    $this->freezeSecond();
    [$failed, $link] = $this->callTool($this->key, 'download_media', ['media_id' => $asset->uuid]);
    expect($failed)->toBeFalse()->and($link['url'])->toBe('https://bucket.example.test/enlace-temporal');
    expect($link['expires_at'])->toBe(now()->addMinutes(7)->toIso8601String());
});

test('las rutas firmadas se limitan por IP, quedan fuera de web y Hestia admite la subida grande', function () {
    foreach (['upload', 'download'] as $action) {
        $route = app('router')->getRoutes()->getByName('api.transfers.'.$action);
        expect($route->gatherMiddleware())->toContain('api', 'signed', 'throttle:api.transfers.'.$action)
            ->not->toContain('web', 'auth:sanctum');
        expect(config('rate_limits.per_ip')['api.transfers.'.$action])->toBeGreaterThan(0);
    }

    $config = file_get_contents(base_path('deploy/hestia/nginx-overrides.conf'));
    preg_match_all('#location ~\\s+([^\\s]+)\\s*\\{([^}]+)}#s', $config, $locations, PREG_SET_ORDER);
    $matching = array_values(array_filter($locations, fn ($location) => preg_match('~'.$location[1].'~D', '/api/v1/transfers/asset/owner/upload')));
    expect($matching)->toHaveCount(1)->and($matching[0][2])->toContain('client_max_body_size 512m;', 'access_log off;');
});

test('un nombre antiguo con separadores se entrega como nombre de archivo seguro', function () {
    $asset = transferReady($this->owner, $this->bytes);
    $asset->update(['original_name' => 'Álbum\\día.png']);
    $link = $this->getJson("/api/v1/media/$asset->uuid/download-link", ['Authorization' => 'Bearer '.$this->key])->assertOk()->json();
    expect($link['name'])->toBe('Álbum\\día.png');
    $response = $this->get($link['url'])->assertOk();
    expect($response->headers->get('Content-Disposition'))->toContain("filename*=utf-8''".rawurlencode('Álbum_día.png'));
});

test('la subida firmada avisa con 503 si el analizador de audio no responde', function () {
    [, $ticket] = $this->callTool($this->key, 'manage_resources', ['brand_id' => $this->brand->uuid, 'action' => 'upload'] + transferInput($this->bytes));
    $this->partialMock(MediaUploadService::class)->shouldReceive('receiveLocal')->andThrow(new StudioAudioProbeUnavailable('El analizador no está disponible.'));

    $this->call('PUT', $ticket['upload']['url'], [], [], [], ['HTTP_ACCEPT' => 'application/json'], $this->bytes)
        ->assertServiceUnavailable()->assertJsonPath('message', 'El analizador no está disponible.');
    $this->assertDatabaseHas('audit_logs', ['channel' => 'signed-url', 'action' => 'upload_media', 'outcome' => 'error', 'detail' => 'HTTP 503']);
});

test('un PUT firmado corto conserva la reserva y admite reintentar el mismo enlace', function () {
    [, $ticket] = $this->callTool($this->key, 'manage_resources', ['brand_id' => $this->brand->uuid, 'action' => 'upload'] + transferInput($this->bytes));
    $asset = MediaAsset::ownedBy($this->owner)->where('uuid', $ticket['id'])->firstOrFail();
    $url = $ticket['upload']['url'];
    $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'image/png'], substr($this->bytes, 0, 60))
        ->assertUnprocessable()->assertJsonPath('message', 'La subida está incompleta. Vuelve a enviar el archivo completo.');
    expect($asset->refresh()->status)->toBe(MediaAsset::STATUS_PENDING);
    expect(Storage::disk('local')->allFiles(dirname($asset->path)))->toBe([]);
    $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'image/png'], $this->bytes)
        ->assertOk()->assertJsonPath('asset.status', MediaAsset::STATUS_READY);
});

test('un archivo borrado al recibir el PUT firmado devuelve un 404 público y auditado', function () {
    [, $ticket] = $this->callTool($this->key, 'manage_resources', ['brand_id' => $this->brand->uuid, 'action' => 'upload'] + transferInput($this->bytes));
    $asset = MediaAsset::ownedBy($this->owner)->where('uuid', $ticket['id'])->firstOrFail();
    $disk = Storage::disk('local');
    $mock = Mockery::mock($disk);
    $mock->shouldReceive('writeStream')->once()->andReturnUsing(function ($file, $stream) use ($disk, $asset) {
        $asset->delete();

        return $disk->writeStream($file, $stream);
    });
    Storage::set('local', $mock);

    $this->call('PUT', $ticket['upload']['url'], [], [], [], ['CONTENT_TYPE' => 'image/png'], $this->bytes)
        ->assertNotFound()->assertJsonPath('message', 'Recurso no encontrado.');
    $this->assertDatabaseHas('audit_logs', [
        'channel' => 'signed-url', 'action' => 'upload_media', 'resource_uuid' => $asset->uuid, 'outcome' => 'denied', 'detail' => 'HTTP 404',
    ]);
    expect($disk->allFiles(dirname($asset->path)))->toBe([]);
});

test('los intentos válidos de PUT se limitan por archivo incluso desde varias IP', function () {
    $payload = ['brand_id' => $this->brand->uuid, 'action' => 'upload'] + transferInput($this->bytes);
    [, $ticket] = $this->callTool($this->key, 'manage_resources', $payload);
    [, $other] = $this->callTool($this->key, 'manage_resources', $payload);
    $url = $ticket['upload']['url'];
    $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'image/png'], $this->bytes)->assertOk();
    $put = fn (string $url, int $i) => $this->call('PUT', $url, [], [], [], ['REMOTE_ADDR' => '192.0.2.'.$i], $this->bytes);

    foreach (range(1, 6) as $i) {
        $put($url.'&alterado=1', $i)->assertForbidden();
    }
    foreach (range(1, 5) as $i) {
        $put($url, $i)->assertConflict();
    }
    $put($url, 7)->assertTooManyRequests();
    $put($other['upload']['url'], 7)->assertOk();
});

test('la descarga web usa un nombre seguro para archivos anteriores', function () {
    $asset = transferReady($this->owner, $this->bytes);
    $asset->update(['original_name' => 'Álbum\\día.png']);
    $response = $this->actingAs($this->owner)->get(route('media.download', $asset))->assertOk();
    expect($response->headers->get('Content-Disposition'))->toContain("filename*=utf-8''".rawurlencode('Álbum_día.png'));
});
