<?php

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\DesignShare;
use App\Models\Studio\StudioFont;
use App\Models\User;
use App\Services\Studio\StudioAssets;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->owner = User::factory()->create();
    $this->brand = Brand::factory()->for($this->owner)->create();
    Storage::disk('local')->put('media/foto.png', 'contenido-de-la-imagen');
    $this->image = MediaAsset::factory()->for($this->owner)->create(['disk' => 'local', 'path' => 'media/foto.png', 'mime' => 'image/png', 'kind' => 'image', 'status' => 'listo', 'width' => 10, 'height' => 10]);
    app(StudioAssets::class)->attach($this->owner, $this->brand, $this->image->id);
    $this->imageUrl = route('studio.assets.file', [$this->brand, $this->image->uuid]);
    $this->actingAs($this->owner);
});

function cacheTestFont($test): array
{
    return $test->post('/brands/'.$test->brand->uuid.'/studio/fonts', [
        'file' => UploadedFile::fake()->createWithContent('SpaceGrotesk.ttf', file_get_contents(base_path('tests/Fixtures/fonts/SpaceGrotesk-Variable.ttf'))),
    ], ['Accept' => 'application/json'])->assertCreated()->json('font');
}

/** Disco que falla si se leen bytes: solo admite comprobar permisos y etiquetas. */
function forbidReads(string $disk): void
{
    $mock = Mockery::mock(Storage::disk($disk));
    $mock->shouldNotReceive('get', 'readStream');
    Storage::set($disk, $mock);
}

test('un recurso se guarda solo en el navegador y se revalida sin volver a enviarlo', function () {
    $first = $this->get($this->imageUrl)->assertOk()->assertHeader('Cache-Control', 'no-cache, private');
    expect($first->streamedContent())->toBe('contenido-de-la-imagen')->and($first->headers->get('ETag'))->not->toBeNull();

    forbidReads('local');
    $again = $this->get($this->imageUrl, ['If-None-Match' => $first->headers->get('ETag')])->assertStatus(304);
    expect($again->headers->get('Cache-Control'))->toBe('no-cache, private')->and($again->headers->has('Content-Length'))->toBeFalse();
});

test('un rango condicional solo continúa el mismo archivo', function () {
    $etag = $this->get($this->imageUrl)->headers->get('ETag');

    expect($this->get($this->imageUrl, ['Range' => 'bytes=0-3', 'If-Range' => $etag])->assertStatus(206)->streamedContent())->toBe('cont')
        ->and($this->get($this->imageUrl, ['Range' => 'bytes=0-3', 'If-Range' => '"otro"'])->assertOk()->streamedContent())->toBe('contenido-de-la-imagen');
});

test('una fuente se envía por partes sin cargarla ni resumirla, y se revalida', function () {
    $font = cacheTestFont($this);
    $stored = StudioFont::query()->where('uuid', $font['id'])->firstOrFail();
    $disk = Storage::disk($stored->disk);
    $mock = Mockery::mock($disk);
    $mock->shouldNotReceive('get');
    Storage::set($stored->disk, $mock);

    $first = $this->get($font['file_url'])->assertOk()->assertHeader('Content-Type', 'font/woff2')->assertHeader('Cache-Control', 'no-cache, private')
        ->assertHeader('Content-Length', (string) $font['size']);
    expect(hash('sha256', $first->streamedContent()))->toBe($font['sha256'])->and($first->headers->get('ETag'))->toBe('"'.$font['sha256'].'"');

    Storage::set($stored->disk, $disk);
    forbidReads($stored->disk);
    $this->get($font['file_url'], ['If-None-Match' => '"'.$font['sha256'].'"'])->assertStatus(304);
});

test('quien pierde el acceso no recibe ni una revalidación', function () {
    $document = StudioDocument::blank();
    $document['pages'][0]['elements'][] = ['id' => 'foto', 'type' => 'image', 'asset_id' => $this->image->uuid, 'x' => 0, 'y' => 0, 'width' => 10, 'height' => 10];
    $design = app(StudioService::class)->create($this->owner, $this->brand, ['name' => 'Compartido', 'document' => $document]);
    $reader = User::factory()->create();
    $share = DesignShare::query()->create(['design_id' => $design->id, 'owner_id' => $this->owner->id, 'user_id' => $reader->id, 'role' => 'reader']);
    $url = route('studio.shared.asset', [$design, $this->image->uuid]);

    $etag = $this->actingAs($reader)->get($url)->assertOk()->assertHeader('Cache-Control', 'no-cache, private')->headers->get('ETag');
    $this->get($url, ['If-None-Match' => $etag])->assertStatus(304);

    $share->delete();
    $this->get($url, ['If-None-Match' => $etag])->assertNotFound();
    $this->get($this->imageUrl, ['If-None-Match' => $etag])->assertNotFound();
});
