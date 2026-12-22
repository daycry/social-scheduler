<?php

use App\Models\Brand;
use App\Models\Studio\Design;
use App\Models\User;
use App\Services\Studio\StudioAutomation;
use App\Services\Studio\StudioChartSpec;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioService;
use App\Services\Studio\StudioTemplatePalette;
use App\Services\Studio\StudioTemplates;
use Illuminate\Support\Facades\DB;

const WHITE_KIT = ['palette' => ['#ffffff', '#2563eb', '#111111']];
const NAVY_KIT = ['palette' => ['#0b1120', '#f97316', '#ffffff']];

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->actingAs($this->user);
    $this->studio = app(StudioService::class);
    $this->identity = fn (array $document, array $reference, array $kit): array => app(StudioAutomation::class)->applyKit($this->user, $this->brand, $document, $reference, $kit);
});

function safetyLayer(string $id, string $type, array $box, array $extra = []): array
{
    [$x, $y, $width, $height] = $box;

    return ['id' => $id, 'type' => $type, 'x' => $x, 'y' => $y, 'width' => $width, 'height' => $height] + $extra
        + ($type === 'text' ? ['text' => 'Hola', 'fontFamily' => 'Inter', 'fontSize' => 40, 'fontWeight' => 400] : []);
}

function safetyDocument(string $background, array $elements): array
{
    $document = StudioDocument::blank();
    $document['pages'][0]['background'] = $background;
    $document['pages'][0]['elements'] = $elements;

    return $document;
}

/** @return array<string, mixed> relleno de cada capa por su id, con el fondo de la página */
function safetyFills(array $document): array
{
    $page = $document['pages'][0];

    return ['fondo' => $page['background']] + array_column($page['elements'], 'fill', 'id');
}

function safetyTable(array $style): array
{
    return safetyLayer('tabla', 'table', [0, 0, 900, 200], ['table' => ['rows' => [['Mes', 'Ventas'], ['Enero', '10']], 'header' => true] + $style]);
}

/** Como devuelve MySQL una columna JSON: claves por longitud y después por orden alfabético. */
function mysqlOrder(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }
    $value = array_map(mysqlOrder(...), $value);
    if (! array_is_list($value)) {
        uksort($value, fn (string $a, string $b): int => strlen($a) <=> strlen($b) ?: strcmp($a, $b));
    }

    return $value;
}

test('un texto sobre una foto o un vídeo conserva su color', function (string $type, array $reference) {
    $document = safetyDocument('#ffffff', [
        safetyLayer('medio', $type, [0, 0, 1080, 1080]),
        safetyLayer('titular', 'text', [90, 90, 800, 80], ['fill' => '#ffffff']),
    ]);
    $result = ($this->identity)($document, $reference, NAVY_KIT)['document'];

    expect(safetyFills($result))->toMatchArray(['fondo' => '#0b1120', 'titular' => '#ffffff']);
})->with(['foto' => 'image', 'vídeo' => 'video'])->with([
    'paleta de muestra' => [StudioService::SAMPLE_KIT], 'kit anterior' => [WHITE_KIT], 'kit sin colores en común' => [['palette' => ['#aa0000', '#00aa00']]],
]);

test('con una foto parcial solo conserva su color el texto que está encima', function () {
    $photo = safetyLayer('foto', 'image', [0, 0, 1080, 500]);
    $result = ($this->identity)(safetyDocument('#ffffff', [
        $photo,
        safetyLayer('encima', 'text', [90, 90, 800, 80], ['fill' => '#ffffff']),
        safetyLayer('debajo', 'text', [90, 700, 800, 80], ['fill' => '#111827']),
        safetyLayer('agrupada', 'group', [0, 800, 500, 200], ['elements' => [safetyLayer('foto2', 'image', [0, 0, 500, 200])]]),
        safetyLayer('sobre grupo', 'text', [50, 850, 300, 60], ['fill' => '#ffffff']),
    ]), StudioService::SAMPLE_KIT, NAVY_KIT)['document'];

    expect(safetyFills($result))->toMatchArray(['fondo' => '#0b1120', 'encima' => '#ffffff', 'debajo' => '#ffffff', 'sobre grupo' => '#ffffff']);
});

test('una página oscura con foto y un kit claro no oscurece el texto de la foto', function () {
    $result = ($this->identity)(safetyDocument('#111827', [
        safetyLayer('foto', 'image', [0, 0, 1080, 500]),
        safetyLayer('encima', 'text', [90, 90, 800, 80], ['fill' => '#ffffff']),
        safetyLayer('debajo', 'text', [90, 700, 800, 80], ['fill' => '#ffffff']),
    ]), StudioService::SAMPLE_KIT, ['palette' => ['#fff7ed', '#ea580c', '#1c1917']])['document'];

    expect(safetyFills($result))->toMatchArray(['fondo' => '#fff7ed', 'encima' => '#ffffff', 'debajo' => '#1c1917']);
});

test('una tabla con colores elegidos a mano los conserva', function () {
    $style = ['headerFill' => '#b91c1c', 'headerColor' => '#fef2f2', 'textColor' => '#7f1d1d', 'cellFill' => '#fff1f2', 'borderColor' => '#dddddd'];
    $document = safetyDocument('#ffffff', [safetyTable($style), safetyLayer('titular', 'text', [0, 300, 800, 80], ['fill' => '#111111'])]);

    expect(($this->identity)($document, WHITE_KIT, WHITE_KIT)['changed'])->toBeFalse()
        ->and(($this->identity)($document, WHITE_KIT, NAVY_KIT)['document']['pages'][0]['elements'][0]['table'])->toMatchArray($style);
});

test('una tabla a mano cambia solo los colores del kit anterior y sigue siendo legible', function () {
    $style = ['headerFill' => '#2563eb', 'headerColor' => '#ffffff', 'textColor' => '#7f1d1d', 'cellFill' => '#fff1f2', 'borderColor' => '#dddddd'];
    $table = ($this->identity)(safetyDocument('#ffffff', [safetyTable($style)]), WHITE_KIT, NAVY_KIT)['document']['pages'][0]['elements'][0]['table'];

    expect($table)->toMatchArray(['headerFill' => '#f97316', 'headerColor' => '#0b1120', 'textColor' => '#7f1d1d', 'cellFill' => '#fff1f2']);
});

test('la cabecera transparente de una tabla usa la tinta', function () {
    $document = safetyDocument('#ffffff', [safetyTable(['headerFill' => '#00000000', 'headerColor' => '#ffffff'])]);

    expect(($this->identity)($document, [], WHITE_KIT)['document']['pages'][0]['elements'][0]['table'])->toMatchArray(['headerFill' => '#00000000', 'headerColor' => '#111111']);
});

test('una tabla transparente sobre un panel oscuro conserva su texto claro', function () {
    $style = ['headerFill' => '#00000000', 'headerColor' => '#ffffff', 'textColor' => '#f0f0f0', 'cellFill' => '#ffffff00', 'borderColor' => '#dddddd'];
    $document = safetyDocument('#ffffff', [
        safetyLayer('panel', 'rect', [0, 0, 1000, 300], ['fill' => '#1f2937']),
        safetyTable($style),
        safetyLayer('titular', 'text', [0, 400, 800, 80], ['fill' => '#111827']),
    ]);

    expect(($this->identity)($document, StudioService::SAMPLE_KIT, WHITE_KIT)['document']['pages'][0]['elements'][1]['table'])->toMatchArray($style);
});

test('un gráfico conserva las series elegidas a mano y asigna por función el que nadie ha tocado', function () {
    $chart = fn (array $chart): array => safetyDocument('#ffffff', [safetyLayer('grafico', 'chart', [0, 0, 900, 400], ['chart' => $chart])]);
    $result = fn (array $document): array => ($this->identity)($document, WHITE_KIT, NAVY_KIT)['document']['pages'][0]['elements'][0]['chart'];
    $custom = ['options' => ['kind' => 'bar', 'palette' => ['#b91c1c', '#2563eb']]];

    expect($result($chart($custom))['options']['palette'])->toBe(['#b91c1c', '#f97316'])
        ->and($result($chart(['options' => ['kind' => 'bar', 'palette' => StudioChartSpec::PALETTE]]))['options']['palette'][0])->toBe('#f97316')
        ->and($result($chart([]))['style']['background'])->toBe('#0b1120');
});

test('cambiar de marca dos veces da lo mismo que pasar a la última', function (array $middlePalette) {
    $first = ['palette' => ['#ffffff', '#1d4ed8', '#111111']];
    $second = ['palette' => $middlePalette];
    $third = ['palette' => ['#ffffff', '#be123c', '#111111']];
    $document = safetyDocument('#ffffff', [
        safetyLayer('boton', 'rect', [0, 0, 400, 200], ['fill' => '#1d4ed8']),
        safetyLayer('en_boton', 'text', [20, 60, 300, 60], ['fill' => '#ffffff']),
        safetyLayer('titular', 'text', [0, 300, 800, 80], ['fill' => '#111111']),
        safetyLayer('enlace', 'text', [0, 400, 800, 80], ['fill' => '#1d4ed8']),
        safetyTable([]),
        safetyLayer('grafico', 'chart', [0, 700, 900, 200], ['chart' => []]),
    ]);
    $middle = ($this->identity)($document, $first, $second)['document'];

    // El gráfico necesita un conjunto de datos guardado; el resto debe poder guardarse.
    $stored = $middle;
    array_pop($stored['pages'][0]['elements']);

    expect(app(StudioDocument::class)->validate($this->user, $this->brand, $stored))->toBe($stored)
        ->and(($this->identity)($middle, $second, $second)['changed'])->toBeFalse()
        ->and(StudioDocument::equals(($this->identity)($middle, $second, $third)['document'], ($this->identity)($document, $first, $third)['document']))->toBeTrue();
})->with([
    'acento sin contraste' => [['#ffffff', '#ffe600', '#111111']], 'acento medio' => [['#ffffff', '#66c6a9', '#111111']],
    'fondo oscuro' => [['#0b1120', '#f97316', '#f8fafc']], 'acento neutro' => [['#0b1120', '#759b95', '#f8fafc']], 'acento muy oscuro' => [['#0b1120', '#0d3281', '#f8fafc']],
]);

test('un color ajustado guarda el de la marca y el que la persona pone después manda', function () {
    $yellow = ['palette' => ['#ffffff', '#ffe600', '#111111']];
    $document = safetyDocument('#ffffff', [safetyLayer('enlace', 'text', [0, 400, 800, 80], ['fill' => '#1d4ed8']), safetyLayer('boton', 'rect', [0, 0, 400, 200], ['fill' => '#1d4ed8'])]);
    $repaired = ($this->identity)($document, ['palette' => ['#ffffff', '#1d4ed8', '#111111']], $yellow)['document'];
    $link = $repaired['pages'][0]['elements'][0];

    expect($link['theme']['fill'])->toBe(['color' => '#ffe600', 'on' => '#ffffff', 'min' => 4.5, 'value' => $link['fill']])
        ->and(StudioTemplatePalette::contrast($link['fill'], '#ffffff'))->toBeGreaterThanOrEqual(4.5);

    $repaired['pages'][0]['elements'][0]['fill'] = '#047857';
    $result = ($this->identity)($repaired, $yellow, ['palette' => ['#ffffff', '#be123c', '#111111']])['document']['pages'][0]['elements'][0];
    expect($result['fill'])->toBe('#047857')->and($result)->not->toHaveKey('theme');
});

test('una figura de color claro de la marca no se oscurece', function () {
    $document = safetyDocument('#ffffff', [safetyLayer('boton', 'rect', [0, 0, 400, 200], ['fill' => '#1d4ed8'])]);
    $result = ($this->identity)($document, ['palette' => ['#ffffff', '#1d4ed8', '#111111']], ['palette' => ['#ffffff', '#facc15', '#111111']])['document'];

    expect(safetyFills($result)['boton'])->toBe('#facc15');
});

test('reaplicar el mismo kit no crea una revisión aunque la base de datos reordene las claves', function () {
    $this->studio->updateKit($this->user, $this->brand, WHITE_KIT);
    $design = $this->studio->create($this->user, $this->brand, ['name' => 'Portada', 'document' => app(StudioTemplates::class)->document($this->user, $this->brand, 'neon-feed')]);
    DB::table('studio_designs')->where('id', $design->id)->update(['document' => json_encode(mysqlOrder($design->document), JSON_PRESERVE_ZERO_FRACTION)]);

    $this->postJson('/studio/designs/'.$design->uuid.'/apply-kit', ['revision' => 1])->assertOk()
        ->assertJsonPath('kit.changed', false)->assertJsonPath('design.revision', 1);
});

test('comparar documentos ignora el orden de las claves pero no el de las listas ni los tipos', function () {
    $document = safetyDocument('#ffffff', [safetyLayer('a', 'text', [0, 0, 10, 10]), safetyLayer('b', 'text', [0, 0, 10, 10])]);
    $swapped = $document;
    $swapped['pages'][0]['elements'] = array_reverse($swapped['pages'][0]['elements']);

    expect(StudioDocument::equals($document, mysqlOrder($document)))->toBeTrue()
        ->and(StudioDocument::equals($document, $swapped))->toBeFalse()
        ->and(StudioDocument::equals(['x' => 1], ['x' => 1.0]))->toBeTrue()
        ->and(StudioDocument::equals(['x' => '1'], ['x' => 1]))->toBeFalse()
        ->and(StudioDocument::equals(['text' => '1e1'], ['text' => '10']))->toBeFalse()
        ->and(StudioDocument::equals(['x' => null], ['y' => null]))->toBeFalse();
});

test('un tema vacío enviado por la API no se guarda', function (int $version) {
    $document = safetyDocument('#ffffff', [safetyLayer('grupo', 'group', [0, 0, 500, 200], ['theme' => [], 'elements' => [safetyLayer('t', 'text', [0, 0, 100, 50], ['theme' => (object) []])]])]);
    $document['pages'][0]['theme'] = (object) [];
    $document['schema_version'] = $version;
    if ($version === 2) {
        $document['timeline'] = ['fps' => 30, 'audio_tracks' => []];
    }
    $this->postJson(route('studio.designs.store', $this->brand), ['name' => 'Vacío', 'document' => $document])->assertCreated();

    expect(Design::query()->sole()->getRawOriginal('document'))->not->toContain('"theme"');
})->with([1, 2]);

test('un texto con papel de fuente y sin cuerpo ni grosor recibe la identidad', function () {
    $this->studio->updateKit($this->user, $this->brand, WHITE_KIT + ['fonts' => ['Montserrat']]);
    $document = app(StudioTemplates::class)->document($this->user, $this->brand, 'editorial-feed');
    $font = ['family' => 'Inter', 'weight' => 400, 'size' => 40];
    $text = array_diff_key(safetyLayer('sin_cuerpo', 'text', [0, 0, 900, 60], ['theme' => ['font' => ['role' => 'text', 'value' => $font] + $font]]), ['fontSize' => true, 'fontWeight' => true]);
    $document['pages'][0]['elements'][] = $text;
    $design = $this->studio->create($this->user, $this->brand, ['name' => 'API', 'document' => $document]);
    $elements = $this->postJson('/studio/designs/'.$design->uuid.'/apply-kit', ['revision' => 1])->assertOk()->json('design.document.pages.0.elements');

    expect(end($elements))->toMatchArray(['fontFamily' => 'Montserrat', 'fontSize' => StudioDocument::DEFAULT_FONT_SIZE, 'fontWeight' => 400]);
});

test('el grosor elegido a mano se conserva al reaplicar la identidad', function () {
    $kit = WHITE_KIT + ['fonts' => ['Montserrat', 'DM Sans']];
    $this->studio->updateKit($this->user, $this->brand, $kit);
    $document = app(StudioTemplates::class)->document($this->user, $this->brand, 'dato-cuadrado');
    $index = array_search('Cifra', array_column($document['pages'][0]['elements'], 'name'), true);
    expect($document['pages'][0]['elements'][$index]['fontWeight'])->toBe(800);

    $document['pages'][0]['elements'][$index]['fontWeight'] = 400;
    foreach (range(1, 2) as $pass) {
        $document = ($this->identity)($document, $kit, $kit)['document'];
        expect($document['pages'][0]['elements'][$index]['fontWeight'])->toBe(400, 'pasada '.$pass);
    }
});

test('un color repetido en el kit anterior toma el valor de su primera posición', function () {
    $document = safetyDocument('#ffffff', [safetyLayer('figura', 'rect', [0, 0, 400, 200], ['fill' => '#1d4ed8'])]);
    $result = ($this->identity)($document, ['palette' => ['#1d4ed8', '#ffffff', '#1d4ed8']], ['palette' => ['#be123c', '#ffffff', '#fde68a']])['document'];

    expect(safetyFills($result)['figura'])->toBe('#be123c');
});

test('una página transparente se lee como blanca', function () {
    $document = safetyDocument('#00000000', [
        safetyLayer('titular', 'text', [0, 300, 800, 80], ['fill' => '#111827']),
        safetyLayer('boton', 'rect', [0, 0, 400, 200], ['fill' => '#7c3aed']),
    ]);

    expect(safetyFills(($this->identity)($document, StudioService::SAMPLE_KIT, WHITE_KIT)['document']))
        ->toBe(['fondo' => '#00000000', 'titular' => '#111111', 'boton' => '#2563eb'])
        ->and(safetyFills(($this->identity)($document, StudioService::SAMPLE_KIT, NAVY_KIT)['document'])['titular'])->toBe('#0b1120');
});

test('un texto a mano que no se lee sobre el relleno nuevo conserva también el relleno', function (array $style, array $kept, array $kit) {
    $table = ($this->identity)(safetyDocument('#ffffff', [safetyTable($style), safetyLayer('titular', 'text', [0, 400, 800, 80], ['fill' => '#111111'])]), WHITE_KIT, $kit)['document']['pages'][0]['elements'][0]['table'];

    expect($table)->toMatchArray($kept)
        ->and(StudioTemplatePalette::contrast($table['textColor'], $table['cellFill']))->toBeGreaterThanOrEqual(4.5)
        ->and(StudioTemplatePalette::contrast($table['headerColor'], $table['headerFill']))->toBeGreaterThanOrEqual(4.5);
})->with([
    'celdas' => [['textColor' => '#7f1d1d'], ['textColor' => '#7f1d1d', 'cellFill' => '#ffffff', 'headerFill' => '#f97316'], NAVY_KIT],
    'cabecera' => [['headerColor' => '#fde68a', 'headerFill' => '#1e3a8a'], ['headerColor' => '#fde68a', 'headerFill' => '#1e3a8a'], NAVY_KIT],
    'cabecera por defecto' => [['headerColor' => '#fefce8'], ['headerColor' => '#fefce8', 'headerFill' => '#7c3aed'], NAVY_KIT],
    'cabecera del kit anterior' => [['headerColor' => '#fefce8', 'headerFill' => '#2563eb'], ['headerColor' => '#fefce8', 'headerFill' => '#2563eb'], NAVY_KIT],
    'se sigue leyendo' => [['textColor' => '#7f1d1d'], ['textColor' => '#7f1d1d', 'cellFill' => '#fff7ed'], ['palette' => ['#fff7ed', '#ea580c', '#1c1917']]],
]);

test('un gráfico con textos o series a mano conserva el fondo si dejan de verse', function (array $chart, array $kept, array $series) {
    $document = safetyDocument('#ffffff', [safetyLayer('grafico', 'chart', [0, 0, 900, 400], ['chart' => $chart]), safetyLayer('titular', 'text', [0, 500, 800, 80], ['fill' => '#111111'])]);
    ['style' => $style, 'options' => $options] = ($this->identity)($document, WHITE_KIT, NAVY_KIT)['document']['pages'][0]['elements'][0]['chart'];

    expect($style)->toMatchArray($kept)->and(array_slice($options['palette'], 0, count($series)))->toBe($series);
    foreach (['text_color', 'axis_color'] as $text) {
        expect(StudioTemplatePalette::contrast($style[$text], $style['background']))->toBeGreaterThanOrEqual(3);
    }
    expect(StudioTemplatePalette::contrast($style['grid_color'], $style['background']))->toBeLessThan(2);
})->with([
    'texto' => [['style' => ['text_color' => '#7f1d1d']], ['background' => '#ffffff', 'text_color' => '#7f1d1d'], ['#f97316']],
    'eje' => [['style' => ['axis_color' => '#1e293b']], ['background' => '#ffffff', 'axis_color' => '#1e293b'], ['#f97316']],
    'series' => [['options' => ['kind' => 'bar', 'palette' => ['#1e293b', '#0f172a']]], ['background' => '#ffffff'], ['#1e293b', '#0f172a']],
    'serie añadida' => [['options' => ['kind' => 'bar', 'palette' => [...StudioChartSpec::PALETTE, '#1f2937']]], ['background' => '#ffffff'], StudioChartSpec::PALETTE],
    'fondo medio a mano' => [['style' => ['background' => '#767676']], ['background' => '#767676', 'text_color' => '#ffffff', 'axis_color' => '#ffffff'], ['#f97316']],
    'series visibles' => [['options' => ['kind' => 'bar', 'palette' => ['#ef4444', '#2563eb']]], ['background' => '#0b1120', 'text_color' => '#ffffff'], ['#ef4444', '#f97316']],
]);

test('volver a los colores del editor después de aplicar el kit es una elección de la persona', function () {
    $applied = ($this->identity)(safetyDocument('#ffffff', [safetyTable([]), safetyLayer('titular', 'text', [0, 400, 800, 80], ['fill' => '#111111'])]), WHITE_KIT, NAVY_KIT)['document'];
    expect($applied['pages'][0]['elements'][0]['table'])->toMatchArray(['cellFill' => '#0b1120', 'headerFill' => '#f97316']);

    $applied['pages'][0]['elements'][0]['table'] = array_replace($applied['pages'][0]['elements'][0]['table'], ['cellFill' => '#ffffff', 'textColor' => '#111827']);
    expect(($this->identity)($applied, NAVY_KIT, NAVY_KIT)['changed'])->toBeFalse()
        ->and(($this->identity)($applied, NAVY_KIT, ['palette' => ['#0f172a', '#22c55e', '#f8fafc']])['document']['pages'][0]['elements'][0]['table'])
        ->toMatchArray(['cellFill' => '#f8fafc', 'textColor' => '#111827', 'headerFill' => '#22c55e']);
});
