<?php

use App\Services\Studio\Bulk\BulkDocument;
use App\Services\Studio\Bulk\BulkSlots;
use App\Services\Studio\Bulk\BulkTable;
use App\Services\Studio\Bulk\BulkTextFit;
use App\Services\Studio\StudioTextFit;
use Illuminate\Validation\ValidationException;

function bulkElement(string $id, string $type, array $extra = []): array
{
    return $extra + ['id' => $id, 'type' => $type, 'x' => 0, 'y' => 0, 'width' => 400, 'height' => 100];
}

function bulkPage(string $id, array $elements): array
{
    return ['id' => $id, 'name' => $id, 'background' => '#ffffff', 'duration' => 5, 'elements' => $elements];
}

function bulkDocumentOf(array ...$pages): array
{
    return ['schema_version' => 1, 'width' => 1080, 'height' => 1080, 'pages' => $pages];
}

test('los huecos son los campos, los textos sin campos y las imágenes, también dentro de grupos', function () {
    $photo = '0190a0a0-0000-7000-8000-000000000001';
    $document = bulkDocumentOf(
        bulkPage('p1', [
            bulkElement('titular', 'text', ['name' => 'Titular', 'text' => 'Gran oferta']),
            bulkElement('precio', 'text', ['text' => 'Solo {{ precio }} €']),
            bulkElement('bloqueado', 'text', ['text' => 'Aviso legal', 'locked' => true]),
            bulkElement('oculto', 'text', ['text' => 'No se ve', 'visible' => false]),
            bulkElement('g', 'group', ['elements' => [bulkElement('foto', 'image', ['asset_id' => $photo]), bulkElement('sin_nombre', 'text', ['text' => "Dos\nlíneas"])]]),
            bulkElement('gb', 'group', ['locked' => true, 'elements' => [bulkElement('logo', 'image', ['asset_id' => $photo])]]),
        ]),
        bulkPage('p2', [bulkElement('tabla', 'table', ['table' => ['rows' => [['{{ciudad}}']], 'header' => true]]), bulkElement('forma', 'rect')]),
    );

    expect(BulkSlots::of($document))->toBe([
        ['key' => 'field:ciudad', 'kind' => 'field', 'label' => 'ciudad', 'page' => 2, 'sample' => null],
        ['key' => 'field:precio', 'kind' => 'field', 'label' => 'precio', 'page' => 1, 'sample' => null],
        ['key' => 'text:titular', 'kind' => 'text', 'label' => 'Titular', 'page' => 1, 'sample' => 'Gran oferta'],
        ['key' => 'image:foto', 'kind' => 'image', 'label' => 'Imagen 1', 'page' => 1, 'sample' => $photo],
        ['key' => 'text:sin_nombre', 'kind' => 'text', 'label' => 'Dos líneas', 'page' => 1, 'sample' => 'Dos líneas'],
    ]);
});

test('el mapeo se propone por nombre sin mayúsculas ni tildes y no elige entre capas con el mismo nombre', function () {
    $slots = [
        ['key' => 'field:precio_final', 'kind' => 'field', 'label' => 'precio_final'], ['key' => 'text:a', 'kind' => 'text', 'label' => 'Título'],
        ['key' => 'text:b', 'kind' => 'text', 'label' => 'Texto'], ['key' => 'text:c', 'kind' => 'text', 'label' => 'Texto'], ['key' => 'image:d', 'kind' => 'image', 'label' => 'Foto'],
    ];

    expect(BulkSlots::propose($slots, ['Nombre', 'TITULO', 'Precio final', 'texto', 'foto', 'Otra']))->toBe([
        'slots' => [['slot' => 'field:precio_final', 'column' => 'Precio final'], ['slot' => 'text:a', 'column' => 'TITULO'], ['slot' => 'image:d', 'column' => 'foto']],
        'name_column' => 'Nombre',
    ]);
});

test('una fila rellena campos, textos e imágenes y deja intacto lo que no tiene columna', function () {
    $document = bulkDocumentOf(bulkPage('p1', [
        bulkElement('a', 'text', ['text' => '{{nombre}} en {{nombre}}', 'fontSize' => 40]),
        bulkElement('g', 'group', ['elements' => [bulkElement('b', 'text', ['text' => 'Original']), bulkElement('c', 'image', ['template_photo' => 'cafe', 'height' => 400])]]),
        bulkElement('d', 'text', ['text' => 'Se queda']),
    ]));
    $result = BulkDocument::apply($document, ['field:nombre' => 'Sol', 'text:b' => 'Un {{texto}} literal', 'image:c' => ['id' => 'nueva', 'width' => 1600, 'height' => 900]]);
    [$a, $group, $d] = $result['pages'][0]['elements'];

    expect($a)->toMatchArray(['text' => 'Sol en Sol', 'fontSize' => 40])
        ->and($group['elements'][0]['text'])->toBe('Un {{texto}} literal')
        ->and($group['elements'][1])->toMatchArray(['asset_id' => 'nueva', 'x' => 0, 'y' => 0])->not->toHaveKey('template_photo')
        ->and($d['text'])->toBe('Se queda');
});

test('la foto cubre el hueco con las mismas cuentas que «Reemplazar foto» del editor', function (array $case) {
    $element = BulkDocument::cover(array_replace(bulkElement('foto', 'image', ['template_photo' => 'cafe']), $case['frame']), ['id' => 'nueva'] + $case['photo']);

    expect($element['asset_id'])->toBe('nueva')->and($element)->not->toHaveKey('template_photo');
    foreach ($case['expected'] as $key => $value) {
        expect((float) $element[$key])->toBe((float) $value);
    }
})->with(fn () => array_map(fn (array $case) => [$case], array_column(json_decode(file_get_contents(dirname(__DIR__, 3).'/Fixtures/studio/photo-cover.json'), true, flags: JSON_THROW_ON_ERROR), null, 'name')));

test('la tabla ignora filas en blanco, completa las cortas y acepta números', function () {
    $table = BulkTable::inline([' Título ', "Pre\ncio"], [["Uno\r\ndos ", 12.5], [null, '  '], ['Tres'], []]);

    expect($table->columns)->toBe(['Título', 'Pre cio'])->and($table->rows)->toBe([["Uno\ndos", '12.5'], ['Tres', '']]);
});

test('la tabla rechaza lo que no puede ser un lote', function (array $columns, array $rows, string $message) {
    config(['studio.bulk.max_rows' => 3]);
    expect(fn () => BulkTable::inline($columns, $rows))->toThrow(ValidationException::class, $message);
})->with([
    'sin columnas' => [[], [['a']], 'entre 1 y 30 columnas'],
    'demasiadas columnas' => [range(1, 31), [['a']], 'tiene 31'],
    'columna sin nombre' => [['A', ' '], [['a']], 'La columna 2 no tiene nombre'],
    'nombres repetidos' => [['Título', 'título'], [['a']], 'mismo nombre: «título»'],
    'sin filas' => [['A'], [[''], [null]], 'no tiene filas con datos'],
    'demasiadas filas' => [['A'], [['1'], ['2'], ['3'], ['4']], 'hasta 3 filas; la tabla tiene 4'],
    'celdas de más' => [['A'], [['1', '2']], 'La fila 1 tiene más celdas que columnas'],
    'celda enorme' => [['A'], [[str_repeat('x', 10001)]], 'más de 10000 caracteres'],
    'celda que no es texto' => [['A'], [[['x']]], 'no es texto ni número'],
]);

/** Un titular de una línea a 80 px con el precio 160 px por debajo de su borde superior. */
function bulkHeadline(array $extra = []): array
{
    return ['id' => 'titular', 'type' => 'text', 'x' => 60, 'y' => 60, 'width' => 600, 'height' => 90, 'text' => 'Café solo', 'fontFamily' => 'Inter', 'fontWeight' => 700, 'fontSize' => 80, 'lineHeight' => 1] + $extra;
}

function bulkFit(array $elements, string $text): array
{
    $document = bulkDocumentOf(bulkPage('p1', $elements));

    return (new BulkTextFit($document))->apply(BulkDocument::apply($document, ['text:titular' => $text]));
}

/** Tamaño y altura con los que queda el titular. */
function bulkFitted(array $element): array
{
    $font = ['family' => $element['fontFamily'], 'weight' => $element['fontWeight'], 'style' => 'normal'];

    return [$element['fontSize'], StudioTextFit::height(StudioTextFit::lines($element['text'], $element['width'], $font, $element['fontSize']), $element['fontSize'], $element['lineHeight'])];
}

test('un texto más largo se reduce lo justo para no tapar la capa de debajo', function (array $below) {
    [$document, $overflow] = bulkFit([bulkHeadline(), $below], 'Café de especialidad de Etiopía');
    [$size, $height] = bulkFitted($document['pages'][0]['elements'][0]);

    expect($size)->toBeLessThan(80)->toBeGreaterThanOrEqual(48)->and($height)->toBeLessThanOrEqual(160.0)->and($overflow)->toBe([]);
    [, $taller] = bulkFitted(['fontSize' => $size + 1] + $document['pages'][0]['elements'][0]);
    expect($taller)->toBeGreaterThan(160.0);
})->with([
    'otro texto' => fn () => bulkElement('precio', 'text', ['y' => 220, 'text' => '3 €']),
    'una foto dentro de un grupo' => fn () => bulkElement('g', 'group', ['x' => 100, 'y' => 200, 'scaleX' => 2, 'scaleY' => 2, 'elements' => [bulkElement('foto', 'image', ['y' => 10])]]),
    'una forma girada' => fn () => bulkElement('forma', 'rect', ['x' => 200, 'y' => 320, 'width' => 400, 'height' => 100, 'rotation' => -90, 'scaleX' => 0.25]),
]);

test('un texto que cabe, o que solo tiene página por debajo, conserva su tamaño', function (array $elements, string $text) {
    [$document, $overflow] = bulkFit($elements, $text);

    expect($document['pages'][0]['elements'][0]['fontSize'])->toBe(80)->and($overflow)->toBe([]);
})->with([
    'más corto' => [fn () => [bulkHeadline(), bulkElement('precio', 'text', ['y' => 160, 'text' => '3 €'])], 'Té'],
    'sin nada debajo' => [fn () => [bulkHeadline()], 'Café de especialidad de Etiopía tostado en casa'],
    'con una capa al lado' => [fn () => [bulkHeadline(), bulkElement('foto', 'image', ['x' => 700, 'y' => 160])], 'Café de especialidad de Etiopía'],
    'con una capa oculta debajo' => [fn () => [bulkHeadline(), bulkElement('foto', 'image', ['y' => 160, 'visible' => false])], 'Café de especialidad de Etiopía'],
    'sobre su propio fondo' => [fn () => [bulkHeadline(), bulkElement('fondo', 'rect', ['y' => 0, 'height' => 1080])], 'Café de especialidad de Etiopía'],
]);

test('si no cabe ni al 60 %, se queda en ese tamaño y se avisa', function (array $elements, string $text) {
    [$document, $overflow] = bulkFit($elements, $text);

    expect(BulkDocument::elements($document)['titular']['fontSize'])->toBe(48)->and($overflow)->toBe(['titular']);
})->with([
    'demasiadas líneas' => [fn () => [bulkHeadline(), bulkElement('precio', 'text', ['y' => 180, 'text' => '3 €'])], 'Café de especialidad de Etiopía tostado en casa cada mañana'],
    'una palabra más ancha que la caja' => [fn () => [bulkHeadline()], 'Electroencefalográficamente'],
    'girado: solo cuenta su propia caja' => [fn () => [bulkHeadline(['rotation' => 90])], 'Café de especialidad de Etiopía tostado en casa cada mañana'],
    'dentro de un grupo girado' => [fn () => [bulkElement('g', 'group', ['rotation' => 10, 'elements' => [bulkHeadline()]])], 'Café de especialidad de Etiopía tostado en casa cada mañana'],
]);

test('el hueco parte de la caja guardada aunque la medida de la fuente calcule más líneas de las que se ven', function () {
    // En Arial, «Producto de la semana» ocupa una línea de esta caja, pero la medida prudente calcula dos.
    $headline = ['x' => 80, 'y' => 700, 'width' => 920, 'height' => 95, 'fontFamily' => 'Arial', 'fontSize' => 84, 'lineHeight' => 1.2, 'text' => 'Producto de la semana'] + bulkHeadline();
    [$document, $overflow] = bulkFit([$headline, bulkElement('precio', 'text', ['x' => 80, 'y' => 860, 'text' => '3 €'])], 'Mermelada de higo con nueces y un nombre larguísimo que no cabe en una línea');

    expect($document['pages'][0]['elements'][0]['fontSize'])->toBe(51)->and($overflow)->toBe(['titular']);
});
