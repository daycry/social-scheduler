<?php

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Site;
use App\Models\SmartLink;
use App\Models\User;

/** Las pantallas que eligen imágenes con el selector de Recursos solo reciben las que ya tienen puestas (N-RE-15). */
beforeEach(function () {
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->image = fn (string $name) => MediaAsset::factory()->for($this->user)->create(['original_name' => $name]);
});

test('SmartLinks envía su avatar y las imágenes de sus bloques aunque haya muchas más recientes', function () {
    [$avatar, $block] = [($this->image)('avatar.jpg'), ($this->image)('bloque.jpg')];
    $link = SmartLink::forceCreate(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'slug' => 'mi-marca', 'title' => 'Mi marca', 'avatar_media_id' => $avatar->id]);
    $link->blocks()->create(['position' => 0, 'type' => 'image', 'label' => 'Oferta', 'url' => 'https://example.com', 'media_id' => $block->id]);
    MediaAsset::factory()->for($this->user)->count(55)->create();

    $images = collect($this->actingAs($this->user)->get(route('smartlinks.index', ['brand_id' => $this->brand->uuid]))->viewData('page')['props']['images']);

    expect($images->pluck('name')->sort()->values()->all())->toBe(['avatar.jpg', 'bloque.jpg'])
        ->and($images->first())->toHaveKeys(['id', 'kind', 'thumbnail_url', 'preview_url']);
});

test('SmartLinks sin página todavía no envía ninguna imagen', function () {
    ($this->image)('suelta.jpg');

    $this->actingAs($this->user)->get(route('smartlinks.index', ['brand_id' => $this->brand->uuid]))
        ->assertInertia(fn ($page) => $page->component('SmartLinks/Index')->where('images', []));
});

test('el editor de sitios envía las imágenes de todas sus páginas, también las de galería', function () {
    [$single, $gallery] = [($this->image)('portada.jpg'), ($this->image)('galeria.jpg')];
    ($this->image)('suelta.jpg');
    $foreign = MediaAsset::factory()->create();
    $site = Site::forceCreate(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'slug' => 'mi-sitio', 'title' => 'Mi sitio', 'draft' => ['pages' => [
        ['key' => 'aaaa0001', 'slug' => 'inicio', 'title' => 'Inicio', 'menu' => true, 'blocks' => [['key' => 'b1', 'type' => 'image', 'media_id' => $single->uuid, 'alt' => '', 'caption' => '']]],
        ['key' => 'aaaa0002', 'slug' => 'fotos', 'title' => 'Fotos', 'menu' => true, 'blocks' => [['key' => 'b2', 'type' => 'gallery', 'items' => [['media_id' => $gallery->uuid, 'alt' => ''], ['media_id' => $foreign->uuid, 'alt' => '']]]]],
    ]]]);

    $images = collect($this->actingAs($this->user)->get(route('sites.edit', $site))->viewData('page')['props']['images']);

    expect($images->pluck('name')->sort()->values()->all())->toBe(['galeria.jpg', 'portada.jpg']);
});

test('editar marca envía la imagen elegida y no la lista de imágenes del usuario', function () {
    $avatar = ($this->image)('logo.png');
    ($this->image)('suelta.jpg');
    $this->brand->update(['avatar_media_id' => $avatar->id]);

    $this->actingAs($this->user)->get(route('brands.edit', $this->brand))
        ->assertInertia(fn ($page) => $page->component('Brands/Form')->missing('images')->missing('avatar_url')
            ->where('avatar.id', $avatar->uuid)->where('avatar.name', 'logo.png'));

    $this->brand->update(['avatar_media_id' => null]);
    $this->actingAs($this->user)->get(route('brands.edit', $this->brand))->assertInertia(fn ($page) => $page->where('avatar', null));
    $this->actingAs($this->user)->get(route('brands.create'))->assertInertia(fn ($page) => $page->where('brand', null)->missing('images'));
});
