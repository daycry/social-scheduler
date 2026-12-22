<?php

use App\Models\Brand;
use App\Models\Studio\Design;
use App\Models\Studio\DesignFolder;
use App\Models\Studio\DesignRevision;
use App\Models\User;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function markedDocument(string $marker): array
{
    $document = StudioDocument::blank();
    $document['pages'][0]['elements'][] = ['id' => 'texto', 'type' => 'text', 'text' => $marker, 'x' => 0, 'y' => 0, 'width' => 100, 'height' => 40, 'fontSize' => 20, 'fill' => '#111111', 'fontFamily' => 'Arial'];

    return $document;
}

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->design = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Cartel', 'document' => markedDocument('inicial')]);
    $this->actingAs($this->user);
    $this->save = fn (int $revision, string $marker, bool $autosave = true) => $this->patchJson(route('studio.designs.update', $this->design), [
        'name' => 'Cartel', 'document' => markedDocument($marker), 'revision' => $revision, 'kit_revision' => 1, 'autosave' => $autosave,
    ]);
});

test('un autoguardado envía el documento una vez, no lo vuelve a leer y no lo devuelve', function () {
    ($this->save)(1, 'primera')->assertOk();
    ($this->save)(2, 'segunda')->assertOk();

    DB::enableQueryLog();
    $response = ($this->save)(3, 'tercera {{precio}}')->assertOk();
    $queries = collect(DB::getQueryLog());
    DB::disableQueryLog();

    $carriesDocument = fn (array $query) => collect($query['bindings'])->contains(fn ($value) => is_string($value) && str_contains($value, 'tercera'));
    $readsDocument = fn (array $query) => preg_match('/^select (\*|.*"document")/', $query['query']) === 1 && preg_match('/from "studio_design(s|_revisions)"/', $query['query']) === 1;

    expect($queries->filter($carriesDocument))->toHaveCount(1)
        ->and($queries->filter($readsDocument)->pluck('query')->all())->toBe([])
        ->and($queries->count())->toBeLessThanOrEqual(15);
    expect($response->json('design'))->toMatchArray(['id' => $this->design->uuid, 'name' => 'Cartel', 'revision' => 4, 'template_fields' => ['precio'], 'unrecognized_fields' => []])
        ->and(array_keys($response->json('design')))->not->toContain('document');
});

test('la revisión guarda el mismo documento y el mismo kit que el diseño', function (bool $autosave) {
    ($this->save)(1, 'definitiva', $autosave)->assertOk();

    $design = $this->design->fresh();
    $revision = DesignRevision::ownedBy($this->user)->where('design_id', $design->id)->where('revision', 2)->sole();
    expect(json_encode($design->document))->toContain('definitiva')
        ->and($revision->document)->toBe($design->document)
        ->and($revision->kit_reference)->toBe($design->kit_reference)
        ->and($revision->autosave)->toBe($autosave)
        ->and($revision->author_id)->toBe($this->user->id)
        ->and($revision->created_at)->not->toBeNull();
})->with(['autoguardado' => true, 'guardado' => false]);

test('la carga sin documento trae las demás columnas del diseño', function () {
    $folder = DesignFolder::query()->create(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'name' => 'Campaña']);
    $this->design->update(['folder_id' => $folder->id]);

    $light = Design::ownedBy($this->user)->withoutDocument()->findOrFail($this->design->id);

    expect(array_keys($light->getAttributes()))->toEqualCanonicalizing(array_values(array_diff(Schema::getColumnListing('studio_designs'), ['document'])));
});

test('guardar un diseño ajeno, archivado o inexistente responde 404', function () {
    $this->actingAs(User::factory()->create());
    ($this->save)(1, 'ajeno')->assertNotFound();

    $this->actingAs($this->user);
    $this->design->delete();
    ($this->save)(1, 'archivado')->assertNotFound();
    $this->design->forceDelete();
    ($this->save)(1, 'inexistente')->assertNotFound();
});
