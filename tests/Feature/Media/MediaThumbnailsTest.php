<?php

use App\Jobs\GenerateMediaThumbnail;
use App\Models\Brand;
use App\Models\BrandCollaborator;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Studio\StudioAssets;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

beforeEach(function () {
    config(['filesystems.media' => 'local']);
    $this->disk = Storage::fake('local');
    $this->owner = User::factory()->create();
    $this->brand = Brand::factory()->for($this->owner)->create();
    $this->actingAs($this->owner);
});

test('una subida lista encola el derivado en media', function () {
    Queue::fake();
    $png = UploadedFile::fake()->image('cartel.png', 800, 600)->getContent();
    $reservation = $this->postJson(route('media.store'), ['name' => 'cartel.png', 'mime' => 'image/png', 'size' => strlen($png)])->assertCreated();
    Queue::assertNothingPushed();
    $this->call('PUT', $reservation->json('upload.url'), [], [], [], [], $png)->assertOk()->assertJsonPath('asset.status', 'listo');
    Queue::assertPushedOn('media', GenerateMediaThumbnail::class);
});

test('la respuesta de subida y el sondeo presentan la misma miniatura si el derivado ya está listo', function () {
    if ((new Process([config('media.ffmpeg'), '-version']))->run() !== 0) {
        $this->markTestSkipped('La generación del JPEG necesita ffmpeg.');
    }
    $png = UploadedFile::fake()->image('cartel.png')->getContent();
    $reservation = $this->postJson(route('media.store'), ['name' => 'cartel.png', 'mime' => 'image/png', 'size' => strlen($png)])->assertCreated();
    $id = $reservation->json('asset.id');
    $result = $this->call('PUT', $reservation->json('upload.url'), [], [], [], [], $png)->assertOk();
    $url = "/media/$id/thumbnail";
    $this->getJson(route('media.show', $id))->assertJsonPath('asset.thumbnail_url', $url);
    $result->assertJsonPath('asset.thumbnail_url', $url);
});

test('la marca sirve el derivado histórico con caché privada y valida el vínculo incluso ante un ETag conocido', function (bool $video) {
    $factory = MediaAsset::factory()->for($this->owner);
    $ffmpeg = new Process([config('media.ffmpeg'), '-version']);
    if ($ffmpeg->run() !== 0) {
        $this->markTestSkipped('La generación del JPEG necesita ffmpeg.');
    }
    if ($video) {
        $bytes = (new Process([config('media.ffmpeg'), '-v', 'error', '-f', 'lavfi', '-i', 'color=red:s=800x400:d=0.2', '-threads', '1', '-movflags', 'frag_keyframe+empty_moov', '-f', 'mp4', 'pipe:1']))->mustRun()->getOutput();
        $asset = $factory->video()->create();
    } else {
        $bytes = UploadedFile::fake()->image('foto.jpg', 800, 400)->getContent();
        $asset = $factory->create();
    }
    $this->disk->put($asset->path, $bytes);
    $assets = app(StudioAssets::class);
    $assets->attach($this->owner, $this->brand, $asset->id);
    $pending = $assets->present($this->brand, $asset);
    expect($pending)->toHaveKey('thumbnail_url')->and($pending['thumbnail_url'])->toBeNull();

    $this->artisan('media:thumbnails', ['--brand' => $this->brand->uuid, '--limit' => 1])->assertSuccessful();
    $url = $assets->present($this->brand, $asset->fresh())['resource_thumbnail_url'];
    expect($url)->toBe("/brands/{$this->brand->uuid}/studio/assets/{$asset->uuid}/thumbnail");
    $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $jpeg = $response->getContent();
    expect(getimagesizefromstring($jpeg))->toMatchArray([0 => 480, 1 => 240, 'mime' => 'image/jpeg']);
    expect($response->headers->get('Cache-Control'))->toContain('private', 'max-age=');
    $etag = $response->headers->get('ETag');
    expect($etag)->not->toBeEmpty();
    $headers = ['If-None-Match' => $etag];
    $this->get($url, $headers)->assertStatus(304);
    $other = Brand::factory()->for($this->owner)->create();
    $this->get(str_replace($this->brand->uuid, $other->uuid, $url), $headers)->assertNotFound();
    $guest = User::factory()->create();
    BrandCollaborator::create(['brand_id' => $this->brand->id, 'owner_id' => $this->owner->id, 'user_id' => $guest->id]);
    $this->actingAs($guest)->get($url, $headers)->assertNotFound();
    $this->actingAs(User::factory()->create())->get($url, $headers)->assertNotFound();
})->with(['imagen' => false, 'vídeo' => true]);

test('un fallo del codificador conserva la subida y su original', function () {
    config(['media.ffmpeg' => 'missing-ffmpeg-for-test']);
    Log::spy();
    $png = UploadedFile::fake()->image('cartel.png')->getContent();
    $reservation = $this->postJson(route('media.store'), ['name' => 'cartel.png', 'mime' => 'image/png', 'size' => strlen($png)])->assertCreated();
    $id = $this->call('PUT', $reservation->json('upload.url'), [], [], [], [], $png)->assertOk()->assertJsonPath('asset.status', 'listo')->json('asset.id');
    $asset = MediaAsset::where('uuid', $id)->sole();
    Log::shouldHaveReceived('warning')->with('media.thumbnail_failed', Mockery::on(fn ($c) => $c['media_id'] === $asset->id))->once();
    expect($asset->thumbnailUrl($this->brand))->toBeNull()->and($this->disk->get($asset->path))->toBe($png);
});

test('el histórico respeta la marca y el límite y permite reintentar un fallo de ffmpeg', function () {
    $assets = app(StudioAssets::class);
    $other = Brand::factory()->for($this->owner)->create();
    $ids = [];
    foreach ([$other, $this->brand, $this->brand] as $brand) {
        $asset = MediaAsset::factory()->for($this->owner)->video()->create();
        $this->disk->put($asset->path, 'incompleto');
        $assets->attach($this->owner, $brand, $asset->id);
        $ids[] = $asset->id;
    }
    config(['media.ffmpeg' => 'missing-ffmpeg-for-test']);
    Log::spy();
    $args = ['--brand' => $this->brand->uuid, '--limit' => 1];
    $this->artisan('media:thumbnails', $args)->assertSuccessful();
    Log::shouldHaveReceived('warning')->with('media.thumbnail_failed', Mockery::on(fn ($c) => $c['media_id'] === $ids[1]))->once();
    expect(MediaAsset::findOrFail($ids[1])->isReady())->toBeTrue();
    Queue::fake();
    $this->artisan('media:thumbnails', $args)->assertSuccessful();
    Queue::assertPushed(GenerateMediaThumbnail::class, 1);
    Queue::assertPushed(GenerateMediaThumbnail::class, fn ($job) => $job->assetId === $ids[2]);
    $this->artisan('media:thumbnails', ['--brand' => $this->brand->uuid, '--limit' => 2])->assertSuccessful();
    Queue::assertPushed(GenerateMediaThumbnail::class, fn ($job) => $job->assetId === $ids[1]);
});

test('la transparencia se compone sobre un fondo claro y una imagen opaca no cambia', function (string $format) {
    if ((new Process([config('media.ffmpeg'), '-version']))->run() !== 0) {
        $this->markTestSkipped('La generación del JPEG necesita ffmpeg.');
    }
    $image = imagecreatetruecolor(200, 200);
    imagesavealpha($image, true);
    imagealphablending($image, false);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    imagefilledrectangle($image, 60, 60, 140, 140, imagecolorallocatealpha($image, 20, 20, 20, 0));
    if ($format === 'gif') {
        imagecolortransparent($image, imagecolorat($image, 0, 0));
    }
    ob_start();
    ('image'.$format)($image);
    $asset = MediaAsset::factory()->for($this->owner)->create(['mime' => 'image/'.$format]);
    $this->disk->put($asset->path, ob_get_clean());
    GenerateMediaThumbnail::dispatchSync($asset->id);

    $thumbnail = imagecreatefromstring($this->disk->get($asset->fresh()->thumbnailPath()));
    $level = fn (int $x, int $y) => imagecolorsforindex($thumbnail, imagecolorat($thumbnail, $x, $y))['green'];
    expect($level(6, 6))->toBeGreaterThan(200)->and($level(18, 6))->toBeGreaterThan(200)->and($level(100, 100))->toBeLessThan(40);
})->with(['png', 'gif']);

test('la miniatura de un GIF animado es su primer fotograma', function () {
    if ((new Process([config('media.ffmpeg'), '-version']))->run() !== 0) {
        $this->markTestSkipped('La generación del JPEG necesita ffmpeg.');
    }
    $gif = (new Process([config('media.ffmpeg'), '-v', 'error', '-f', 'lavfi', '-i', 'color=red:s=800x400:r=10:d=0.5', '-f', 'lavfi', '-i', 'color=blue:s=800x400:r=10:d=0.5',
        '-filter_complex', '[0][1]concat=n=2:v=1', '-f', 'gif', 'pipe:1']))->mustRun()->getOutput();
    $asset = MediaAsset::factory()->for($this->owner)->create(['mime' => 'image/gif']);
    $this->disk->put($asset->path, $gif);
    GenerateMediaThumbnail::dispatchSync($asset->id);

    $thumbnail = imagecreatefromstring($this->disk->get($asset->fresh()->thumbnailPath()));
    $pixel = imagecolorsforindex($thumbnail, imagecolorat($thumbnail, 240, 120));
    expect([imagesx($thumbnail), imagesy($thumbnail)])->toBe([480, 240])->and($pixel['red'])->toBeGreaterThan(200)->and($pixel['blue'])->toBeLessThan(60);
});

test('la recuperación programada espera antes de repetir un archivo fallido', function () {
    Queue::fake();
    $new = MediaAsset::factory()->for($this->owner)->create();
    MediaAsset::factory()->for($this->owner)->create()->forceFill(['thumbnail_failed_at' => now()->subHour()])->save();
    $old = tap(MediaAsset::factory()->for($this->owner)->create())->forceFill(['thumbnail_failed_at' => now()->subHours(7)]);
    $old->save();
    $this->artisan('media:thumbnails', ['--cooldown' => 360])->assertSuccessful();
    Queue::assertPushed(GenerateMediaThumbnail::class, 2);
    foreach ([$new, $old] as $asset) {
        Queue::assertPushed(GenerateMediaThumbnail::class, fn ($job) => $job->assetId === $asset->id);
    }
    expect($new->toPublicArray()['thumbnail_pending'])->toBeTrue()->and($old->toPublicArray()['thumbnail_pending'])->toBeFalse();
    expect(collect(app(Schedule::class)->events())->contains(fn ($event) => str_contains((string) $event->command, 'media:thumbnails')))->toBeTrue();
});
