<?php

use App\Jobs\GenerateMediaThumbnail;
use App\Models\Brand;
use App\Models\BrandCollaborator;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Studio\StudioAssets;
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
