<?php

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use App\Services\Studio\StudioService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

test('la identidad de marca abre el kit en la ficha de la marca', function () {
    $owner = User::factory()->create();
    $brand = Brand::factory()->for($owner)->create();
    app(StudioService::class)->updateKit($owner, $brand, [
        'palette' => ['#123456'],
        'fonts' => ['Arial'],
        'logos' => [],
        'guidelines' => 'Prioriza ejemplos concretos.',
        'voice' => 'Cercana y directa.',
    ]);

    $this->actingAs($owner)->get(route('brands.show', ['brand' => $brand, 'tab' => 'identity']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Brands/Show')
            ->where('activeTab', 'identity')
            ->where('identity.maxLogos', 30)
            ->where('identity.kit.palette', ['#123456'])
            ->where('identity.kit.voice', 'Cercana y directa.'));

    $this->get(route('studio.index', ['brand_id' => $brand->uuid, 'tab' => 'brand']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Studio/Index'));
});

test('Identidad reutiliza los archivos de Recursos de su marca y conserva ambas imágenes al recargar', function () {
    $owner = User::factory()->create();
    $brand = Brand::factory()->for($owner)->create();
    $other = Brand::factory()->for($owner)->create();
    $disk = Storage::fake('local');
    config(['filesystems.media' => 'local', 'studio.watermark.logo_max_pixels' => 3_000_000]);
    $this->actingAs($owner);
    $resource = function (Brand $brand, string $name, int $width, int $height): string {
        $png = UploadedFile::fake()->image($name, $width, $height)->getContent();
        $upload = $this->postJson(route('media.store'), ['name' => $name, 'mime' => 'image/png', 'size' => strlen($png)])->assertCreated();
        $ready = $this->call('PUT', $upload->json('upload.url'), [], [], [], [], $png)->assertOk()->assertJsonPath('asset.status', 'listo');

        return $this->postJson(route('studio.assets.store', $brand), ['media_id' => $ready->json('asset.id')])->assertCreated()->json('asset.id');
    };
    $logo = $resource($brand, 'logo.png', 64, 64);
    $mark = $resource($brand, 'watermark-1920x1080.png', 1920, 1080);
    $foreign = $resource($other, 'otra.png', 32, 32);
    $files = $disk->allFiles();
    $this->getJson(route('brands.resources.index', [$brand, 'scope' => 'studio']))->assertOk()
        ->assertJsonCount(2, 'media')->assertJsonFragment(['id' => $logo])->assertJsonFragment(['id' => $mark]);
    $this->getJson(route('studio.kit.show', $brand))->assertOk()->assertJsonCount(0, 'kit.logos')->assertJsonPath('kit.watermark.logo_id', null);
    $settings = ['enabled' => true, 'logo_id' => $mark, 'position' => 'top-left', 'size' => 33, 'opacity' => 55, 'margin' => 7];
    $logos = [$logo, $mark];
    $this->putJson(route('studio.kit.update', $brand), ['logos' => $logos, 'watermark' => $settings])->assertOk();
    $this->putJson(route('studio.kit.update', $brand), ['logos' => [$foreign], 'watermark' => ['logo_id' => $foreign]])
        ->assertUnprocessable()->assertJsonValidationErrors('logos');
    $this->get(route('brands.show', ['brand' => $brand, 'tab' => 'identity']))->assertInertia(fn (Assert $page) => $page
        ->where('identity.kit.logos', $logos)
        ->where('identity.kit.watermark', fn ($saved) => $saved->all() == $settings)
        ->where('identity.watermarkLimits.max_pixels', 3_000_000)
        ->has('identity.assets', 2));
    expect(MediaAsset::count())->toBe(3)->and(StudioAsset::count())->toBe(3)->and($disk->allFiles())->toBe($files);
});

test('eliminar una marca confirma cuál se ha eliminado', function () {
    $owner = User::factory()->create();
    $brand = Brand::factory()->for($owner)->create(['name' => 'Panadería']);

    $this->actingAs($owner)->delete(route('brands.destroy', $brand))
        ->assertRedirect(route('brands.index'))
        ->assertSessionHas('success', 'Marca «Panadería» eliminada.');
});
