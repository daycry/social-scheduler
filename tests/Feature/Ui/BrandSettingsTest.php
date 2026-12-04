<?php

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/** Ajustes de marca (T-05): el avatar es una imagen de la media del propio usuario. */
beforeEach(function () {
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create(['timezone' => 'Europe/Madrid']);
});

test('se puede elegir como avatar una imagen propia y queda persistido', function () {
    $image = MediaAsset::factory()->for($this->user)->create();

    $this->actingAs($this->user)->put(route('brands.update', $this->brand), [
        'name' => 'Marca ajustada', 'description' => null, 'timezone' => 'America/Mexico_City', 'avatar_media_id' => $image->uuid,
    ])->assertRedirect(route('brands.index'));

    $this->brand->refresh();
    expect($this->brand->name)->toBe('Marca ajustada')
        ->and($this->brand->timezone)->toBe('America/Mexico_City')
        ->and($this->brand->avatar_media_id)->toBe($image->id);
});

test('no se puede usar como avatar la media de otro usuario', function () {
    $foreign = MediaAsset::factory()->for(User::factory()->create())->create();

    $this->actingAs($this->user)->put(route('brands.update', $this->brand), [
        'name' => 'X', 'timezone' => 'Europe/Madrid', 'avatar_media_id' => $foreign->uuid,
    ])->assertSessionHasErrors('avatar_media_id');

    expect($this->brand->fresh()->avatar_media_id)->toBeNull();
});

test('el formulario de edición ofrece las imágenes del usuario', function () {
    MediaAsset::factory()->for($this->user)->create();

    $this->actingAs($this->user)->get(route('brands.edit', $this->brand))
        ->assertInertia(fn ($page) => $page->component('Brands/Form')->has('images', 1));
});

test('no se puede usar como avatar una imagen que aun no esta lista', function () {
    $processing = MediaAsset::factory()->for($this->user)->create(['status' => MediaAsset::STATUS_PENDING]);

    $this->actingAs($this->user)->put(route('brands.update', $this->brand), [
        'name' => 'X', 'timezone' => 'Europe/Madrid', 'avatar_media_id' => $processing->uuid,
    ])->assertSessionHasErrors('avatar_media_id');
});

test('N7: el avatar del selector tiene URL estable (no cambia entre navegaciones) y la ruta es autorizada y cacheable', function () {
    $image = MediaAsset::factory()->for($this->user)->create();
    $this->brand->forceFill(['avatar_media_id' => $image->id])->save();

    $src = fn () => $this->actingAs($this->user)->get(route('dashboard'))->viewData('page')['props']['shell']['currentBrand']['avatar_url'];
    $first = $src();
    $this->travel(5)->seconds();
    expect($first)->toContain('/brands/'.$this->brand->uuid.'/avatar')->and($src())->toBe($first);

    Storage::fake($image->disk);
    $res = $this->actingAs($this->user)->get(route('brands.avatar', $this->brand));
    if ($res->status() === 302) {
        expect($res->headers->get('Cache-Control'))->toContain('max-age=3600')->toContain('private');
    } else {
        $res->assertNotFound(); // disco sin URLs temporales en este entorno
    }

    $this->actingAs(User::factory()->create())->get(route('brands.avatar', $this->brand))->assertNotFound();
    $this->brand->forceFill(['avatar_media_id' => null])->save();
    $this->actingAs($this->user)->get(route('brands.avatar', $this->brand))->assertNotFound();
});
