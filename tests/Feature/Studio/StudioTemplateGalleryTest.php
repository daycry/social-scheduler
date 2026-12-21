<?php

use App\Models\Brand;
use App\Models\Studio\Design;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->actingAs($this->user);
    $this->design = function (string $name, bool $template, ?Brand $brand = null): Design {
        $document = ['schema_version' => 1, 'width' => 1080, 'height' => 1080, 'pages' => [['id' => 'p1', 'background' => '#ffffff', 'elements' => []]]];
        $id = $this->postJson(route('studio.designs.store', $brand ?? $this->brand), ['name' => $name, 'document' => $document, 'is_template' => $template])->assertCreated()->json('design.id');

        return Design::where('uuid', $id)->sole();
    };
});

test('la galería es una página propia y solo lista las plantillas de la marca', function () {
    ($this->design)('Mi plantilla', true);
    ($this->design)('Un diseño', false);
    ($this->design)('De otra marca', true, Brand::factory()->for($this->user)->create());

    $this->get(route('studio.templates.index', ['brand_id' => $this->brand->uuid]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Studio/Templates')
            ->where('brand.id', $this->brand->uuid)
            ->has('designs.designs', 1)
            ->where('designs.designs.0.name', 'Mi plantilla')
            ->where('designs.total', 1)
            ->has('templateKit')->has('fonts')->has('folders'));
});

test('la búsqueda de la galería filtra las plantillas propias y no admite otros filtros', function () {
    ($this->design)('Cartel de feria', true);
    ($this->design)('Oferta de enero', true);
    ($this->design)('Oferta sin plantilla', false);

    $this->get(route('studio.templates.index', ['brand_id' => $this->brand->uuid, 'query' => 'oferta', 'templates' => 0, 'archived' => 1]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('designs.designs', 1)
            ->where('designs.designs.0.name', 'Oferta de enero')
            ->where('filters', ['query' => 'oferta']));
});

test('la galería sin marcas se abre vacía y exige sesión', function () {
    $this->actingAs(User::factory()->create())->get(route('studio.templates.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Studio/Templates')->where('brand', null)->where('designs.total', 0));

    auth()->logout();
    $this->get(route('studio.templates.index'))->assertRedirect(route('login'));
});

test('Mis diseños no aplica un filtro de plantillas que la página ya no muestra', function () {
    ($this->design)('Mi plantilla', true);
    ($this->design)('Un diseño', false);

    $this->get(route('studio.index', ['brand_id' => $this->brand->uuid, 'templates' => 1]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Studio/Index')->has('designs.designs', 2)->missing('filters.templates'));
});
