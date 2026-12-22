<?php

use App\Models\Brand;
use App\Models\Studio\StudioFont;
use App\Models\User;
use App\Services\Studio\StudioCharts;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioService;
use App\Services\Studio\StudioTimeline;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->actingAs($this->user);
    $document = StudioDocument::blank(400, 400);
    $document['pages'][0]['elements'] = [['id' => 'titulo', 'type' => 'text', 'text' => 'Hola', 'x' => 0, 'y' => 0, 'width' => 100, 'height' => 40, 'fontSize' => 20, 'fill' => '#111111', 'fontFamily' => 'Atlas']];
    $font = fn (string $family, ?string $archivedAt = null) => StudioFont::create(['brand_id' => $this->brand->id, 'user_id' => $this->user->id, 'family' => $family, 'name' => $family,
        'weight' => 400, 'style' => 'normal', 'mime' => 'font/woff2', 'format' => 'woff2', 'size' => 20, 'status' => 'ready', 'archived_at' => $archivedAt,
        'sha256' => hash('sha256', $family), 'source_sha256' => hash('sha256', $family), 'disk' => 'local', 'path' => $family.'.woff2']);
    $this->atlas = $font('Atlas');
    app(StudioService::class)->updateKit($this->user, $this->brand, ['palette' => ['#222222', '#111827'], 'fonts' => ['Atlas'], 'font_ids' => [$this->atlas->uuid]]);
    $this->design = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Cartel', 'document' => $document]);
});

test('abrir el editor pide el kit una vez y no repite ninguna consulta de tipografías', function () {
    DB::enableQueryLog();
    $data = $this->getJson(route('studio.designs.show', $this->design))->assertOk()->json();
    $queries = collect(DB::getQueryLog());
    DB::disableQueryLog();
    $from = fn (string $table) => $queries->filter(fn (array $query) => str_contains($query['query'], 'from "'.$table.'"'));

    expect($from('studio_brand_kits'))->toHaveCount(1)
        // El catálogo de la marca, la cara que resuelve el documento y las que necesita.
        ->and($from('studio_fonts'))->toHaveCount(3)
        ->and(array_column($data['fonts'], 'id'))->toBe([$this->atlas->uuid])
        ->and(array_column($data['design']['fonts'], 'id'))->toBe([$this->atlas->uuid]);
});

test('una automatización valida el origen una vez y cada resultado otra', function (string $action, array $data, int $results) {
    $documents = new class(app(StudioTimeline::class), app(StudioCharts::class)) extends StudioDocument
    {
        public int $validations = 0;

        public function validate(User $user, Brand $brand, array $document): array
        {
            $this->validations++;

            return parent::validate($user, $brand, $document);
        }
    };
    $this->app->instance(StudioDocument::class, $documents);

    $this->postJson(route('studio.designs.'.$action, $this->design), $data + ['revision' => 1])->assertSuccessful();

    expect($documents->validations)->toBe(1 + $results);
})->with([
    'plantilla' => ['template', ['name' => 'Plantilla'], 1],
    'tamaño' => ['resize', ['width' => 200, 'height' => 200], 1],
    'kit' => ['apply-kit', [], 1],
    'variantes' => ['variants', ['variants' => [['width' => 200, 'height' => 200], ['width' => 300, 'height' => 100], ['width' => 100, 'height' => 300]]], 3],
]);

test('una variante no válida no deja ninguna copia', function () {
    $this->postJson(route('studio.designs.variants', $this->design), ['revision' => 1, 'variants' => [['width' => 200, 'height' => 200], ['width' => 8000, 'height' => 40, 'name' => str_repeat('a', 256)]]])->assertUnprocessable();
    expect(DB::table('studio_designs')->count())->toBe(1);
});
