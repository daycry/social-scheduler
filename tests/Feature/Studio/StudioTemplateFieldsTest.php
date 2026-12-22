<?php

use App\Models\Brand;
use App\Models\User;
use App\Services\Studio\StudioTemplateFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function studioFieldsDocument(array $texts, ?array $cells = null): array
{
    $elements = array_map(fn (string $text, int $i) => ['id' => 't'.$i, 'type' => 'text', 'x' => 0, 'y' => $i * 100, 'width' => 900, 'height' => 80, 'text' => $text], $texts, array_keys($texts));
    if ($cells !== null) {
        $elements[] = ['id' => 'tabla', 'type' => 'table', 'x' => 0, 'y' => 600, 'width' => 900, 'height' => 300, 'table' => ['rows' => $cells, 'header' => true]];
    }

    return ['schema_version' => 1, 'width' => 1080, 'height' => 1080, 'pages' => [['id' => 'p1', 'background' => '#ffffff', 'elements' => $elements]]];
}

dataset('campos', fn () => array_map(fn (array $case) => [$case], json_decode(file_get_contents(dirname(__DIR__, 2).'/Fixtures/studio/template-fields.json'), true, flags: JSON_THROW_ON_ERROR)));

test('detecta los campos y las llaves que no lo son', function (array $case) {
    $document = studioFieldsDocument($case['texts'], $case['cells'] ?? null);
    $names = $case['names'];
    sort($names, SORT_STRING);

    expect(StudioTemplateFields::names($document))->toBe($names)
        ->and(StudioTemplateFields::unrecognized($document))->toBe($case['unrecognized']);
})->with('campos');

test('usar la plantilla rellena textos y celdas con tildes y espacios, y avisa de lo que no reconoce', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $this->actingAs($user);
    $document = studioFieldsDocument(['{{título}} en {{ año }}', '{{dos palabras}}'], [['Precio', '{{ precio }} €']]);
    $template = $this->postJson(route('studio.designs.store', $brand), ['name' => 'Tarifa', 'document' => $document, 'is_template' => true])->assertCreated()
        ->assertJsonPath('design.template_fields', ['año', 'precio', 'título'])
        ->assertJsonPath('design.unrecognized_fields', ['{{dos palabras}}'])->json('design');

    $fields = ['título' => 'Feria', 'año' => '2027', 'precio' => '$1 {{ precio }}'];
    $this->postJson(route('studio.designs.instantiate', $template['id']), ['revision' => 1, 'fields' => $fields])->assertCreated()
        ->assertJsonPath('design.document.pages.0.elements.0.text', 'Feria en 2027')
        ->assertJsonPath('design.document.pages.0.elements.1.text', '{{dos palabras}}')
        ->assertJsonPath('design.document.pages.0.elements.2.table.rows.0.1', '$1 {{ precio }} €');

    $this->postJson(route('studio.designs.instantiate', $template['id']), ['revision' => 1, 'fields' => ['precio' => str_repeat('9', 501)] + $fields])
        ->assertUnprocessable()->assertJsonValidationErrors('fields');
});

test('los nombres de campo se comparan en NFC, venga la tilde junta o separada', function () {
    $decomposed = Normalizer::normalize('año', Normalizer::FORM_D);
    expect($decomposed)->not->toBe('año');
    $document = studioFieldsDocument(['{{'.$decomposed.'}}', '{{año}}']);
    $texts = fn (array $values): array => array_column(StudioTemplateFields::substitute($document, $values)['pages'][0]['elements'], 'text');

    expect(StudioTemplateFields::names($document))->toBe(['año'])
        ->and($texts(['año' => '2027']))->toBe(['2027', '2027'])
        ->and($texts([$decomposed => '2027']))->toBe(['2027', '2027'])
        ->and(fn () => $texts(['año' => '2027', $decomposed => '2028']))->toThrow(ValidationException::class);
});
