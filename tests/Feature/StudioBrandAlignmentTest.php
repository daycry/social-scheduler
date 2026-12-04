<?php

use App\Models\Brand;
use App\Models\User;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioService;
use App\Support\CurrentBrand;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

test('StudioBrandAlignment persiste la marca del diseño propio aunque el enlace traiga otra marca', function () {
    $owner = User::factory()->create();
    $previous = Brand::factory()->for($owner)->create(['name' => 'Alfa']);
    $designBrand = Brand::factory()->for($owner)->create(['name' => 'Beta']);
    $design = app(StudioService::class)->create($owner, $designBrand, [
        'name' => 'Diseño de Beta',
        'document' => StudioDocument::blank(320, 180),
    ]);

    $this->actingAs($owner)->withSession([CurrentBrand::SESSION_KEY => $previous->id])
        ->get(route('studio.designs.edit', ['design' => $design, 'brand_id' => $previous->uuid]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Studio/Editor')
            ->where('brand.id', $designBrand->uuid)
            ->where('shell.currentBrand.id', $designBrand->uuid))
        ->assertSessionHas(CurrentBrand::SESSION_KEY, $designBrand->id);

    $this->get(route('studio.index'))->assertInertia(fn (Assert $page) => $page
        ->where('brand.id', $designBrand->uuid)
        ->where('shell.currentBrand.id', $designBrand->uuid));
});

test('StudioBrandAlignment conserva la marca propia del lector de un diseño compartido', function () {
    Mail::fake();
    $owner = User::factory()->create();
    $reader = User::factory()->create();
    $designBrand = Brand::factory()->for($owner)->create();
    $readerBrand = Brand::factory()->for($reader)->create();
    $design = app(StudioService::class)->create($owner, $designBrand, [
        'name' => 'Diseño compartido',
        'document' => StudioDocument::blank(320, 180),
    ]);

    $this->actingAs($owner)->postJson(route('studio.shares.store', $design), [
        'email' => $reader->email,
        'role' => 'reader',
    ])->assertSuccessful();

    app('auth')->forgetGuards();
    $this->actingAs($reader)->withSession([CurrentBrand::SESSION_KEY => $readerBrand->id])
        ->get(route('studio.designs.edit', $design))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Studio/Review')
            ->where('brand.id', $designBrand->uuid)
            ->where('shell.currentBrand.id', $readerBrand->uuid))
        ->assertSessionHas(CurrentBrand::SESSION_KEY, $readerBrand->id);
});
