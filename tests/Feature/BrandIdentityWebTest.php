<?php

use App\Models\Brand;
use App\Models\User;
use App\Services\Studio\StudioService;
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
            ->where('identity.kit.palette', ['#123456'])
            ->where('identity.kit.voice', 'Cercana y directa.'));

    $this->get(route('studio.index', ['brand_id' => $brand->uuid, 'tab' => 'brand']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Studio/Index'));
});
