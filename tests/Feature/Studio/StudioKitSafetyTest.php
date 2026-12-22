<?php

use App\Models\Brand;
use App\Models\Studio\Design;
use App\Models\User;
use App\Services\Studio\StudioAutomation;
use App\Services\Studio\StudioChartSpec;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioPageSurface;
use App\Services\Studio\StudioService;
use App\Services\Studio\StudioTemplatePalette;
use App\Services\Studio\StudioTemplates;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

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

/** @return array{type: string, angle: int, stops: list<array{offset: int, color: string}>} */
function safetyGradient(string ...$colors): array
{
    return ['type' => 'linear', 'angle' => 90, 'stops' => array_map(fn (string $color, int $index): array => ['offset' => $index, 'color' => $color], $colors, array_keys($colors))];
}

test('el texto y el velo translúcido que cubre una foto conservan sus colores', function (array $veil, array $reference, array $kit) {
    $result = ($this->identity)(safetyDocument('#ffffff', [
        safetyLayer('foto', 'image', [0, 0, 1080, 540]),
        safetyLayer('velo', 'rect', [0, 0, 1080, 540], $veil),
        safetyLayer('titular', 'text', [90, 90, 800, 80], ['fill' => '#ffffff', 'stroke' => '#111827', 'shadow' => ['color' => '#111827', 'blur' => 4, 'offsetX' => 0, 'offsetY' => 2]]),
        safetyLayer('pie', 'text', [90, 700, 800, 60], ['fill' => '#111827']),
    ]), $reference, $kit)['document'];

    expect(safetyFills($result))->toMatchArray(['velo' => $veil['fill'], 'titular' => '#ffffff', 'fondo' => $kit['palette'][0]])
        ->and($result['pages'][0]['elements'][2])->toMatchArray(['stroke' => '#111827'])
        ->and($result['pages'][0]['elements'][2]['shadow']['color'])->toBe('#111827')
        ->and($result['pages'][0]['elements'][3]['fill'])->not->toBe('#111827');
})->with([
    'negro a la mitad' => [['fill' => '#000000', 'opacity' => 0.5]], 'tinta suave' => [['fill' => '#111827', 'opacity' => 0.4]], 'tinta intensa' => [['fill' => '#111827', 'opacity' => 0.6]],
    'color con alfa' => [['fill' => '#00000099']], 'degradado' => [['fill' => safetyGradient('#11182700', '#111827')]],
])->with(['muestra' => [StudioService::SAMPLE_KIT], 'kit anterior' => [['palette' => ['#ffffff', '#2563eb', '#111827']]]])
    ->with(['oscuro' => [NAVY_KIT], 'claro' => [['palette' => ['#fff7ed', '#ea580c', '#1c1917']]]]);

test('un velo que solo cubre parte de una foto conserva su color', function (array $photo, array $text) {
    $result = ($this->identity)(safetyDocument('#ffffff', [
        safetyLayer('foto', 'image', $photo),
        safetyLayer('velo', 'rect', [0, 0, 1080, 1080], ['fill' => '#111827', 'opacity' => 0.4]),
        safetyLayer('titular', 'text', $text, ['fill' => '#ffffff']),
        safetyLayer('pie', 'text', [90, 1000, 800, 60], ['fill' => '#111827']),
    ]), StudioService::SAMPLE_KIT, NAVY_KIT)['document'];

    expect(safetyFills($result))->toMatchArray(['velo' => '#111827']);
})->with([
    'franja sin texto' => [[0, 0, 1080, 300], [90, 800, 800, 80]],
    'foto pequeña con texto' => [[200, 200, 200, 200], [210, 260, 180, 80]],
]);

test('una foto oculta o muy tenue no tapa el fondo', function (array $photo) {
    $result = ($this->identity)(safetyDocument('#ffffff', [
        safetyLayer('foto', 'image', [0, 0, 1080, 1080], $photo),
        safetyLayer('titular', 'text', [90, 90, 800, 80], ['fill' => '#111827']),
    ]), StudioService::SAMPLE_KIT, NAVY_KIT)['document'];

    expect(safetyFills($result))->toMatchArray(['fondo' => '#0b1120', 'titular' => '#ffffff']);
})->with(['oculta' => [['visible' => false]], 'tenue' => [['opacity' => 0.2]]]);

test('un panel de un grupo translúcido sobre una foto cuenta como velo', function () {
    $result = ($this->identity)(safetyDocument('#ffffff', [
        safetyLayer('foto', 'image', [0, 0, 1080, 1080]),
        safetyLayer('grupo', 'group', [0, 0, 1080, 540], ['opacity' => 0.7, 'elements' => [
            safetyLayer('panel', 'rect', [0, 0, 1080, 540], ['fill' => '#111827']), safetyLayer('titular', 'text', [90, 90, 800, 80], ['fill' => '#ffffff']),
        ]]),
    ]), StudioService::SAMPLE_KIT, NAVY_KIT)['document'];

    expect(array_column($result['pages'][0]['elements'][1]['elements'], 'fill'))->toBe(['#111827', '#ffffff']);
});

test('si el tema de la plantilla aclara el velo, el texto añadido a mano se corrige', function () {
    $document = safetyDocument('#ffffff', [
        safetyLayer('foto', 'image', [0, 0, 1080, 1080]),
        safetyLayer('velo', 'rect', [0, 0, 1080, 1080], ['fill' => '#111827', 'opacity' => 0.8, 'theme' => ['fill' => ['slot' => 'ink', 'value' => '#111827']]]),
        safetyLayer('titular', 'text', [90, 90, 800, 80], ['fill' => '#f8fafc']),
    ]);
    $document['theme'] = ['palette' => ['#111827', '#7c3aed', '#ffffff', '#f59e0b']];
    $fills = safetyFills(($this->identity)($document, StudioService::SAMPLE_KIT, NAVY_KIT)['document']);

    expect($fills['velo'])->toBe('#ffffff')->and(StudioTemplatePalette::contrast($fills['titular'], '#ffffff'))->toBeGreaterThanOrEqual(4.5);
});

test('una tabla de celdas translúcidas se lee sobre la mezcla con el panel', function () {
    $table = ($this->identity)(safetyDocument('#ffffff', [
        safetyLayer('panel', 'rect', [0, 0, 1000, 300], ['fill' => '#1f2937']),
        safetyTable(['cellFill' => '#ffffff26', 'textColor' => '#f0f0f0', 'headerFill' => '#ffffff26', 'headerColor' => '#ffffff']),
        safetyLayer('titular', 'text', [0, 400, 800, 80], ['fill' => '#111827']),
    ]), StudioService::SAMPLE_KIT, WHITE_KIT)['document']['pages'][0]['elements'][1]['table'];

    expect($table)->toMatchArray(['cellFill' => '#ffffff26', 'textColor' => '#f0f0f0', 'headerColor' => '#ffffff']);
});

test('un marco sin relleno sobre una foto sigue a la marca', function (string $fill) {
    $result = ($this->identity)(safetyDocument('#ffffff', [
        safetyLayer('foto', 'image', [0, 0, 1080, 1080]),
        safetyLayer('marco', 'rect', [40, 40, 1000, 1000], ['fill' => $fill, 'stroke' => '#2563eb', 'strokeWidth' => 8]),
    ]), WHITE_KIT, NAVY_KIT)['document'];

    expect($result['pages'][0]['elements'][1]['stroke'])->toBe('#f97316');
})->with(['', '#00000000']);

test('un color translúcido cambia de tono pero no de opacidad', function () {
    $result = ($this->identity)(safetyDocument('#fef3c7', [
        safetyLayer('velo', 'rect', [0, 0, 1080, 540], ['fill' => '#7c3aed80']),
        safetyLayer('boton', 'rect', [0, 600, 400, 200], ['fill' => '#0f766e']),
        safetyLayer('titular', 'text', [90, 900, 800, 80], ['fill' => '#1c1917']),
    ]), [], ['palette' => ['#2563eb']])['document'];

    expect(safetyFills($result))->toMatchArray(['velo' => '#2563eb80', 'boton' => '#2563eb']);

    // Sin colores vivos en el kit, la cabecera de la tabla toma el del velo, pero maciza.
    $neutral = ($this->identity)(safetyDocument('#ffffff', [
        safetyLayer('velo', 'rect', [0, 0, 1080, 540], ['fill' => '#7c3aed80']), safetyTable([]), safetyLayer('titular', 'text', [90, 900, 800, 80], ['fill' => '#1c1917']),
    ]), [], ['palette' => ['#ffffff', '#111111']])['document'];
    expect($neutral['pages'][0]['elements'][1]['table']['headerFill'])->toBe('#7c3aed');
});

test('al corregir el contraste se conserva la opacidad del color', function () {
    $result = ($this->identity)(safetyDocument('#ffffff', [
        safetyLayer('nota', 'text', [90, 90, 800, 80], ['fill' => '#7f1d1dcc']),
        safetyLayer('pie', 'text', [90, 700, 800, 60], ['fill' => '#111111']),
    ]), WHITE_KIT, NAVY_KIT)['document'];

    expect(safetyFills($result)['nota'])->toEndWith('cc')->not->toBe('#7f1d1dcc');
});

test('sobre un color, el velo se mide mezclado con lo que tiene debajo', function () {
    // El gris al 40 % sobre blanco queda claro: el texto oscuro se lee y, al oscurecer la página, tiene que aclararse.
    $result = ($this->identity)(safetyDocument('#ffffff', [
        safetyLayer('velo', 'rect', [0, 0, 1080, 540], ['fill' => '#808080', 'opacity' => 0.4]),
        safetyLayer('titular', 'text', [90, 90, 800, 80], ['fill' => '#7f1d1d']),
        safetyLayer('pie', 'text', [90, 700, 800, 60], ['fill' => '#111111']),
    ]), WHITE_KIT, NAVY_KIT)['document'];

    expect($result['pages'][0]['elements'][0]['fill'])->toBe('#808080')
        ->and(StudioTemplatePalette::contrast(safetyFills($result)['titular'], StudioTemplatePalette::mix('#0b1120', '#808080', 0.4)))->toBeGreaterThanOrEqual(4.5);
});

test('sobre un degradado transparente se corrige el texto donde ya se leía', function () {
    $result = ($this->identity)(safetyDocument('#ffffff', [
        safetyLayer('velo', 'rect', [0, 0, 1080, 1080], ['fill' => safetyGradient('#00000000', '#000000')]),
        safetyLayer('titular', 'text', [90, 900, 800, 80], ['fill' => '#ffffff']),
        safetyLayer('pie', 'text', [90, 90, 800, 60], ['fill' => '#111111']),
    ]), WHITE_KIT, NAVY_KIT)['document'];

    expect(StudioTemplatePalette::contrast(safetyFills($result)['titular'], '#000000'))->toBeGreaterThanOrEqual(4.5);
});

test('sobre un degradado sin un color que se lea en todo él solo se corrige lo necesario', function (array $stops, string $accent, float $minimum, bool $kept) {
    $document = safetyDocument('#ffffff', [safetyLayer('titular', 'text', [90, 400, 800, 80], ['fill' => '#ffffff'])]);
    $document['pages'][0]['background'] = safetyGradient('#111111', '#222222');
    $page = ($this->identity)($document, ['palette' => ['#111111', '#222222', '#ffffff']], ['palette' => [...$stops, $accent]])['document']['pages'][0];
    $contrasts = array_map(fn (string $stop): float => StudioTemplatePalette::contrast($page['elements'][0]['fill'], $stop), array_column($page['background']['stops'], 'color'));

    expect(array_column($page['background']['stops'], 'color'))->toBe($stops)
        ->and(min($contrasts))->toBeGreaterThanOrEqual($minimum)
        ->and($page['elements'][0]['fill'] === $accent)->toBe($kept);
})->with([
    'se lee aunque no llegue a 4,5' => [['#ffffff', '#6b7280'], '#94a3b8', 3, false],
    'no se puede leer, pero no desaparece' => [['#ffffff', '#991f29'], '#fff7ed', 2.5, false],
    'no se puede leer y se distingue: queda el de la marca' => [['#00ff00', '#0000ff'], '#ff0000', 2, true],
]);

test('en un grupo cada texto se mide en su propio sitio de la página', function (array $place, array $children) {
    $result = ($this->identity)(safetyDocument('#ffffff', [
        safetyLayer('foto', 'image', [0, 0, 1080, 540]),
        array_replace(safetyLayer('grupo', 'group', [90, 300, 800, 700], ['elements' => [
            safetyLayer('encima', 'text', $children[0], ['fill' => '#ffffff']),
            safetyLayer('fuera', 'text', $children[1], ['fill' => '#111827']),
        ]]), $place),
        safetyLayer('titular', 'text', [90, 1000, 800, 60], ['fill' => '#111827']),
    ]), StudioService::SAMPLE_KIT, NAVY_KIT)['document'];

    expect(array_column($result['pages'][0]['elements'][1]['elements'], 'fill', 'id'))->toBe(['encima' => '#ffffff', 'fuera' => '#ffffff']);

    $light = ($this->identity)(safetyDocument('#111827', [
        safetyLayer('foto', 'image', [0, 0, 1080, 540]),
        array_replace(safetyLayer('grupo', 'group', [90, 300, 800, 700], ['elements' => [
            safetyLayer('encima', 'text', $children[0], ['fill' => '#ffffff']),
            safetyLayer('fuera', 'text', $children[1], ['fill' => '#ffffff']),
        ]]), $place),
    ]), StudioService::SAMPLE_KIT, WHITE_KIT)['document'];

    expect(array_column($light['pages'][0]['elements'][1]['elements'], 'fill', 'id'))->toBe(['encima' => '#ffffff', 'fuera' => '#111111']);
})->with([
    'recto' => [[], [[0, 0, 800, 80], [0, 500, 800, 80]]],
    'escalado' => [['scaleX' => 0.5, 'scaleY' => 0.5], [[0, 0, 800, 80], [0, 1200, 800, 80]]],
    // Girado media vuelta desde su esquina, lo que en el grupo está arriba queda abajo.
    'girado' => [['x' => 890, 'y' => 1000, 'rotation' => 180], [[0, 600, 800, 80], [0, 100, 800, 80]]],
    'volteado' => [['flipY' => true], [[0, 600, 800, 80], [0, 0, 800, 80]]],
]);

test('una foto girada se mide donde se ve', function (array $photo) {
    $result = ($this->identity)(safetyDocument('#ffffff', [
        $photo,
        safetyLayer('encima', 'text', [90, 90, 800, 80], ['fill' => '#ffffff']),
        safetyLayer('fuera', 'text', [90, 900, 800, 60], ['fill' => '#111111']),
    ]), WHITE_KIT, NAVY_KIT)['document'];

    expect(safetyFills($result))->toMatchArray(['encima' => '#ffffff', 'fuera' => '#ffffff']);
})->with([
    'suelta' => [safetyLayer('foto', 'image', [1080, 0, 600, 1080], ['rotation' => 90])],
    'reflejada' => [safetyLayer('grupo', 'group', [0, 0, 2000, 1080], ['flipX' => true, 'elements' => [safetyLayer('foto', 'image', [1000, 0, 1000, 600])]])],
    'en un grupo girado' => [safetyLayer('grupo', 'group', [1080, 0, 600, 1080], ['rotation' => 90, 'elements' => [safetyLayer('foto', 'image', [0, 0, 600, 1080])]])],
]);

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

test('una tabla con un solo color de la marca anterior recibe la identidad en los demás', function () {
    $document = safetyDocument('#ffffff', [
        safetyLayer('titular', 'text', [80, 700, 800, 80], ['fill' => '#1c1917']), safetyLayer('franja', 'rect', [0, 900, 1080, 100], ['fill' => '#ea580c']), safetyTable(['cellFill' => '#fff7ed']),
    ]);
    $table = ($this->identity)($document, ['palette' => ['#fff7ed', '#ea580c', '#1c1917']], WHITE_KIT)['document']['pages'][0]['elements'][2]['table'];

    expect($table)->toMatchArray(['cellFill' => '#ffffff', 'headerFill' => '#2563eb', 'textColor' => '#111111']);
});

test('reaplicar el kit no toca una tabla ni un gráfico con un relleno cambiado a mano', function (string $fill) {
    $cream = ['palette' => ['#fff7ed', '#ea580c', '#1c1917']];
    $document = safetyDocument('#ffffff', [
        safetyLayer('titular', 'text', [80, 700, 800, 80], ['fill' => '#111827']), safetyTable([]), safetyLayer('grafico', 'chart', [0, 300, 900, 300], ['chart' => ['options' => ['kind' => 'column']]]),
    ]);
    $edited = ($this->identity)($document, StudioService::SAMPLE_KIT, $cream)['document'];
    $edited['pages'][0]['elements'][1]['table']['cellFill'] = $fill;
    $edited['pages'][0]['elements'][2]['chart']['style'] = array_replace($edited['pages'][0]['elements'][2]['chart']['style'], ['background' => $fill, 'grid_color' => '#e2e8f0']);

    expect(($this->identity)($edited, $cream, $cream)['changed'])->toBeFalse();
})->with(['oscuro' => ['#1f2937'], 'inicial del editor' => ['#ffffff']]);

test('la muestra de una superficie con muchos colores incluye el más oscuro y el más claro', function (int $dark, int $light) {
    $surface = array_map(fn (int $index): array => array_fill(0, 2, sprintf('#%02x8080', 60 + $index)), range(0, 99));
    [$surface[$dark], $surface[$light]] = [['#000000', '#000000'], ['#ffffff', '#ffffff']];
    $colors = array_column(StudioPageSurface::painted('#80808001', '#80808001', $surface), 1);

    expect(count($colors))->toBe(32)->and(in_array($colors[0], ['#000000', '#010101'], true))->toBeTrue()->and(in_array(end($colors), ['#ffffff', '#fefefe'], true))->toBeTrue();
})->with([[1, 2], [50, 97]]);

test('volver a los colores del editor después de aplicar el kit es una elección de la persona', function () {
    $applied = ($this->identity)(safetyDocument('#ffffff', [safetyTable([]), safetyLayer('titular', 'text', [0, 400, 800, 80], ['fill' => '#111111'])]), WHITE_KIT, NAVY_KIT)['document'];
    expect($applied['pages'][0]['elements'][0]['table'])->toMatchArray(['cellFill' => '#0b1120', 'headerFill' => '#f97316']);

    $applied['pages'][0]['elements'][0]['table'] = array_replace($applied['pages'][0]['elements'][0]['table'], ['cellFill' => '#ffffff', 'textColor' => '#111827']);
    expect(($this->identity)($applied, NAVY_KIT, NAVY_KIT)['changed'])->toBeFalse()
        ->and(($this->identity)($applied, NAVY_KIT, ['palette' => ['#0f172a', '#22c55e', '#f8fafc']])['document']['pages'][0]['elements'][0]['table'])
        ->toMatchArray(['cellFill' => '#f8fafc', 'textColor' => '#111827', 'headerFill' => '#22c55e']);
});

test('reaplicar el kit conserva una corrección que ya no se puede volver a medir', function (Closure $change) {
    $yellow = ['palette' => ['#ffffff', '#ffe600', '#111111']];
    $repaired = ($this->identity)(safetyDocument('#ffffff', [
        safetyLayer('enlace', 'text', [0, 400, 800, 80], ['fill' => '#1d4ed8']), safetyLayer('titular', 'text', [0, 600, 800, 80], ['fill' => '#111111']),
    ]), ['palette' => ['#ffffff', '#1d4ed8', '#111111']], $yellow)['document'];
    expect($repaired['pages'][0]['elements'][0]['theme']['fill']['color'])->toBe('#ffe600');
    $changed = $change($repaired);

    $result = ($this->identity)($changed, $yellow, $yellow);
    expect($result['changed'])->toBeFalse()->and($result['document'])->toEqual($changed);
})->with([
    'texto atenuado' => [fn (array $document): array => array_replace_recursive($document, ['pages' => [['elements' => [['opacity' => 0.4]]]]])],
    'fondo degradado' => [fn (array $document): array => array_replace_recursive($document, ['pages' => [['background' => safetyGradient('#ffffff', '#111111')]]])],
    'foto debajo' => [function (array $document): array {
        $document['pages'][0]['elements'] = [$document['pages'][0]['elements'][0], $document['pages'][0]['elements'][1]];
        array_unshift($document['pages'][0]['elements'], safetyLayer('foto', 'image', [0, 380, 1080, 120]));

        return $document;
    }],
]);

test('editar a mano un color corregido y reaplicar el kit no crea una revisión', function () {
    $this->studio->updateKit($this->user, $this->brand, ['palette' => ['#ffffff', '#1d4ed8', '#111111']]);
    $design = $this->studio->create($this->user, $this->brand, ['name' => 'Enlace', 'document' => safetyDocument('#ffffff', [
        safetyLayer('enlace', 'text', [0, 400, 800, 80], ['fill' => '#1d4ed8']), safetyLayer('titular', 'text', [0, 600, 800, 80], ['fill' => '#111111']),
    ])]);
    $this->studio->updateKit($this->user, $this->brand, ['palette' => ['#ffffff', '#ffe600', '#111111']]);
    $document = $this->postJson('/studio/designs/'.$design->uuid.'/apply-kit', ['revision' => 1])->assertOk()->assertJsonPath('kit.changed', true)->json('design.document');
    expect($document['pages'][0]['elements'][0]['theme']['fill']['color'])->toBe('#ffe600');

    $document['pages'][0]['elements'][0]['fill'] = '#047857';
    DB::table('studio_designs')->where('id', $design->id)->update(['document' => json_encode($document, JSON_PRESERVE_ZERO_FRACTION)]);
    $this->postJson('/studio/designs/'.$design->uuid.'/apply-kit', ['revision' => 2])->assertOk()
        ->assertJsonPath('kit.changed', false)->assertJsonPath('design.revision', 2);
});

test('al cambiar otra vez de marca se pide el contraste del diseño original', function () {
    // Verde 3,09 sobre blanco; el amarillo se oscurece hasta 3,4 y el naranja, con 3,19, ya basta.
    $kit = fn (string $accent): array => ['palette' => ['#ffffff', $accent, '#111111']];
    $document = safetyDocument('#ffffff', [
        safetyLayer('enlace', 'text', [0, 400, 800, 80], ['fill' => '#65a30d']), safetyLayer('titular', 'text', [0, 600, 800, 80], ['fill' => '#111111']),
    ]);
    $yellow = ($this->identity)($document, $kit('#65a30d'), $kit('#ffe600'))['document'];

    expect(StudioTemplatePalette::contrast(safetyFills($yellow)['enlace'], '#ffffff'))->toBeGreaterThan(3.19)
        ->and(safetyFills(($this->identity)($yellow, $kit('#ffe600'), $kit('#d97706'))['document'])['enlace'])->toBe('#d97706');
});

test('un texto atenuado a propósito no se corrige', function () {
    $result = ($this->identity)(safetyDocument('#ffffff', [
        safetyLayer('marca de agua', 'text', [0, 400, 800, 80], ['fill' => '#1d4ed8', 'opacity' => 0.4]), safetyLayer('titular', 'text', [0, 600, 800, 80], ['fill' => '#111111']),
    ]), ['palette' => ['#ffffff', '#1d4ed8', '#111111']], ['palette' => ['#ffffff', '#ffe600', '#111111']])['document'];

    expect(safetyFills($result)['marca de agua'])->toBe('#ffe600');
});

test('un texto que ya se leía mal toma un color de la marca, o blanco o negro, si el kit lo deja ilegible', function (string $button, array $kit, string $expected) {
    $document = safetyDocument('#ffffff', [
        safetyLayer('titular', 'text', [80, 40, 800, 80], ['fill' => '#111111']),
        safetyLayer('boton', 'rect', [80, 600, 300, 100], ['fill' => $button]),
        safetyLayer('llamada', 'text', [90, 610, 280, 80], ['fill' => '#ffffff']),
    ]);
    $result = ($this->identity)($document, ['palette' => [$button, '#111111']], $kit);
    $layer = $result['document']['pages'][0]['elements'][2];

    expect($layer['fill'])->toBe($expected)
        ->and($layer['theme']['fill']['color'])->toBe('#ffffff')
        ->and(($this->identity)($result['document'], $kit, $kit)['changed'])->toBeFalse()
        // Con la marca siguiente vuelve a mandar el color del diseño si se lee.
        ->and(safetyFills(($this->identity)($result['document'], $kit, ['palette' => ['#1d4ed8', '#111111']])['document'])['llamada'])->toBe('#ffffff');
})->with([
    'celeste a amarillo' => ['#0ea5e9', ['palette' => ['#ffe600', '#111111']], '#111111'],
    'naranja a crema' => ['#f97316', ['palette' => ['#fde68a', '#111111']], '#111111'],
    'verde a rosa' => ['#10b981', ['palette' => ['#fbcfe8', '#1e1b4b']], '#1e1b4b'],
    'sin un color de la marca que se lea' => ['#0ea5e9', ['palette' => ['#ffe600', '#fde68a']], '#000000'],
]);

test('un texto que se lee mal donde el kit no cambia nada se queda como está', function () {
    $document = safetyDocument('#ffffff', [
        safetyLayer('titular', 'text', [80, 40, 800, 80], ['fill' => '#2563eb']), safetyLayer('tenue', 'text', [80, 400, 800, 80], ['fill' => '#d1d5db']),
        safetyLayer('tabla', 'table', [80, 600, 800, 200], ['table' => array_replace(LABELLED_TABLE, ['cellFill' => '#ffffff00', 'textColor' => '#d1d5db'])]),
    ]);
    $layers = ($this->identity)($document, WHITE_KIT, ['palette' => ['#ffffff', '#16a34a', '#111111']])['document']['pages'][0]['elements'];

    expect($layers[1]['fill'])->toBe('#d1d5db')->and($layers[2]['table']['textColor'])->toBe('#d1d5db');
});

test('un texto de tabla o gráfico que ya se leía mal no empeora', function () {
    $table = array_replace(LABELLED_TABLE, ['headerFill' => '#f97316']);
    $chart = ['options' => ['kind' => 'column'], 'style' => ['background' => '#f97316', 'text_color' => '#ffffff', 'axis_color' => '#ffffff', 'grid_color' => '#ffffff']];
    $layers = ($this->identity)(safetyDocument('#ffffff', [
        safetyLayer('titular', 'text', [80, 40, 800, 80], ['fill' => '#111111']),
        safetyLayer('tabla', 'table', [80, 300, 800, 200], ['table' => array_replace($table, ['headerColor' => '#fff7ed'])]),
        safetyLayer('grafico', 'chart', [80, 600, 800, 200], ['chart' => $chart]),
    ]), ['palette' => ['#f97316', '#111111']], ['palette' => ['#fde68a', '#111111']])['document']['pages'][0]['elements'];

    expect(StudioTemplatePalette::contrast($layers[1]['table']['headerColor'], $layers[1]['table']['headerFill']))->toBeGreaterThan(2.6)
        ->and(StudioTemplatePalette::contrast($layers[2]['chart']['style']['text_color'], $layers[2]['chart']['style']['background']))->toBeGreaterThan(2.7);
});

test('en una página transparente el contraste se mide sobre blanco', function () {
    $result = ($this->identity)(safetyDocument('#00000000', [
        safetyLayer('enlace', 'text', [0, 400, 800, 80], ['fill' => '#1d4ed8']), safetyLayer('titular', 'text', [0, 600, 800, 80], ['fill' => '#111111']),
    ]), ['palette' => ['#ffffff', '#1d4ed8', '#111111']], ['palette' => ['#ffffff', '#ffe600', '#111111']])['document'];

    expect($result['pages'][0]['elements'][0]['theme']['fill'])->toMatchArray(['color' => '#ffe600', 'on' => '#ffffff'])
        ->and(StudioTemplatePalette::contrast(safetyFills($result)['enlace'], '#ffffff'))->toBeGreaterThanOrEqual(4.5);
});

test('un gráfico transparente se lee sobre lo que tiene debajo', function (array $under, string $fill, array $expected) {
    $style = ['background' => $fill, 'text_color' => '#ffffff', 'axis_color' => '#e5e7eb', 'grid_color' => '#94a3b8'];
    $result = ($this->identity)(safetyDocument('#ffffff', [
        $under,
        safetyLayer('grafico', 'chart', [0, 0, 900, 400], ['chart' => ['style' => $style]]),
        safetyLayer('titular', 'text', [0, 600, 800, 80], ['fill' => '#111827']),
    ]), StudioService::SAMPLE_KIT, NAVY_KIT)['document'];

    expect($result['pages'][0]['elements'][1]['chart']['style'])->toMatchArray($expected);
})->with([
    'panel oscuro' => [safetyLayer('panel', 'rect', [0, 0, 1000, 500], ['fill' => '#1f2937'])], 'foto' => [safetyLayer('foto', 'image', [0, 0, 1000, 500])],
])->with(['sin fondo' => ['#00000000'], 'fondo translúcido' => ['#00000040']])->with([[['text_color' => '#ffffff', 'axis_color' => '#e5e7eb']]]);

/** Tabla de 300 a 516: cabecera, una fila corta y otra de dos líneas. */
const LABELLED_TABLE = ['rows' => [['Mes', 'Ventas'], ['Enero', '10'], ['Febrero, con la campaña de invierno y todas las tiendas', '12']], 'header' => true,
    'textColor' => '#111827', 'headerFill' => '#7c3aed', 'headerColor' => '#ffffff', 'cellFill' => '#ffffff', 'borderColor' => '#cbd5e1'];

test('un rótulo sobre una tabla o un gráfico se lee sobre sus colores nuevos', function (string $page, array $data, int $top, string $ink, array $reference, string $surface) {
    $document = safetyDocument($page, [
        safetyLayer('titular', 'text', [80, 40, 800, 80], ['fill' => StudioTemplatePalette::extreme($page)]),
        safetyLayer('datos', isset($data['rows']) ? 'table' : 'chart', [80, 300, 900, 500], isset($data['rows']) ? ['table' => $data] : ['chart' => $data]),
        safetyLayer('rotulo', 'text', [120, $top, 600, 30], ['fill' => $ink]),
    ]);
    foreach ([NAVY_KIT, WHITE_KIT, ['palette' => ['#16a34a']]] as $kit) {
        $elements = ($this->identity)($document, $reference, $kit)['document']['pages'][0]['elements'];
        expect(StudioTemplatePalette::contrast($elements[2]['fill'], data_get($elements[1], $surface)))->toBeGreaterThanOrEqual(4.5);
    }
})->with([
    'celda de una página oscura' => ['#0b1120', LABELLED_TABLE, 370, '#111827', NAVY_KIT, 'table.cellFill'],
    'cabecera' => ['#ffffff', LABELLED_TABLE, 312, '#ffffff', StudioService::SAMPLE_KIT, 'table.headerFill'],
    'segunda línea de la última fila' => ['#0b1120', LABELLED_TABLE, 455, '#111827', NAVY_KIT, 'table.cellFill'],
    'gráfico' => ['#0b1120', ['options' => ['kind' => 'column']], 500, '#111827', NAVY_KIT, 'chart.style.background'],
    'gráfico oscuro a mano' => ['#ffffff', ['style' => ['background' => '#1f2937', 'text_color' => '#ffffff']], 500, '#ffffff', StudioService::SAMPLE_KIT, 'chart.style.background'],
]);

test('un rótulo por debajo de la última fila de una tabla se lee sobre la página', function () {
    // La caja mide 500 de alto, pero la tabla se dibuja con el de sus filas.
    $elements = ($this->identity)(safetyDocument('#0b1120', [
        safetyLayer('tabla', 'table', [80, 300, 900, 500], ['table' => LABELLED_TABLE]), safetyLayer('rotulo', 'text', [120, 700, 600, 40], ['fill' => '#ffffff']),
    ]), NAVY_KIT, WHITE_KIT)['document']['pages'][0];

    expect(StudioTemplatePalette::contrast($elements['elements'][1]['fill'], $elements['background']))->toBeGreaterThanOrEqual(4.5);
});

test('sobre varios degradados superpuestos cuentan todos los colores del último', function () {
    $glass = fn (string $id, float $opacity, array $colors): array => safetyLayer($id, 'rect', [0, 0, 1080, 600], ['opacity' => $opacity, 'fill' => ['type' => 'linear', 'angle' => 0,
        'stops' => array_map(fn (string $color, int $index): array => ['offset' => $index / 3, 'color' => $color], $colors, array_keys($colors))]]);
    $document = ($this->identity)(safetyDocument('#ffffff', [
        $glass('primero', 0.5, ['#ff0000', '#00ff00', '#0000ff', '#ffffff']),
        $glass('segundo', 0.5, ['#308000', '#803000', '#003080', '#aa00ff']),
        $glass('tercero', 0.5, ['#112233', '#887766', '#55ff00', '#0055ff']),
        $glass('ultimo', 0.9, ['#ffffff', '#f97316', '#fffff0', '#f0ffff']),
        safetyLayer('texto', 'text', [100, 200, 800, 80], ['fill' => '#111111']),
    ]), ['palette' => ['#f97316', '#111111']], ['palette' => ['#0b1120', '#111111']])['document'];

    foreach (['#000000', '#888888'] as $under) {
        expect(StudioTemplatePalette::contrast(safetyFills($document)['texto'], StudioTemplatePalette::mix($under, '#0b1120', 0.9)))->toBeGreaterThanOrEqual(3);
    }
});

test('el coste de una página con velos no se dispara al superponer capas', function () {
    // Con la medida completa en cada punto de cada velo, este diseño tardaba un minuto; ahora, menos de un segundo.
    $random = new Randomizer(new Mt19937(3));
    $hex = fn (): string => sprintf('#%06x', $random->getInt(0, 0xFFFFFF));
    $document = safetyDocument('#ffffff', []);
    foreach (range(0, 49) as $page) {
        $layers = [safetyLayer("logo_$page", 'image', [960, 20, 100, 60])];
        foreach (range(1, 99) as $index) {
            $box = [$random->getInt(0, 700), $random->getInt(0, 700), $random->getInt(200, 600), $random->getInt(200, 600)];
            $color = $hex();
            $layers[] = $index % 4 === 0
                ? safetyLayer("texto_{$page}_$index", 'text', $box, ['fill' => $color])
                : safetyLayer("destello_{$page}_$index", 'ellipse', $box, ['fill' => ['type' => 'radial', 'stops' => [['offset' => 0, 'color' => $color.'80'], ['offset' => 1, 'color' => $color.'00']]]]);
        }
        $document['pages'][$page] = ['id' => "pagina_$page", 'elements' => $layers] + $document['pages'][0];
    }
    $start = hrtime(true);
    ($this->identity)($document, WHITE_KIT, NAVY_KIT);

    expect((hrtime(true) - $start) / 1e9)->toBeLessThan(15);
});

/** Alto de una fila de una línea con el cuerpo inicial del editor. */
const TABLE_ROW = 54;

/**
 * Pinta por su cuenta lo que hay bajo cada texto, con matrices afines y sin usar el código que se prueba.
 *
 * @return array<string, array{color: string, sobre: ?list<string>}> null si hay una foto debajo; un degradado da un color por parada
 */
function safetyReadings(array $document): array
{
    $times = fn (array $a, array $b): array => [
        $a[0] * $b[0] + $a[2] * $b[1], $a[1] * $b[0] + $a[3] * $b[1], $a[0] * $b[2] + $a[2] * $b[3], $a[1] * $b[2] + $a[3] * $b[3],
        $a[0] * $b[4] + $a[2] * $b[5] + $a[4], $a[1] * $b[4] + $a[3] * $b[5] + $a[5],
    ];
    $alpha = fn (string $color): float => hexdec(substr(StudioTemplatePalette::key($color), 7)) / 255;
    $paint = fn (?array $under, mixed $fill, float $opacity): ?array => collect(is_array($fill) ? array_column($fill['stops'], 'color') : [$fill])
        ->pipe(fn ($stops) => match (true) {
            $stops->every(fn (string $stop): bool => $alpha($stop) * $opacity >= 1) => $stops->all(),
            $under === null => null,
            default => collect($under)->flatMap(fn (string $color) => $stops->map(fn (string $stop): string => StudioTemplatePalette::mix($color, $stop, $alpha($stop) * $opacity)))->all(),
        });
    // La identidad también cambia un gráfico translúcido sobre una foto: ahí no hay ni foto a la vista ni un color que medir.
    $data = fn (?array $under, string $fill, float $opacity): array => $paint($under, $fill, $opacity) ?? [];
    $flat = [];
    $flatten = function (array $elements, array $outer, float $opacity) use (&$flatten, &$flat, $times): void {
        foreach ($elements as $element) {
            // Todas las tablas de estas pruebas tienen dos filas de una línea.
            $element['height'] = $element['type'] === 'table' ? 2 * TABLE_ROW : $element['height'];
            ['width' => $w, 'height' => $h] = $element;
            $angle = deg2rad($element['rotation'] ?? 0);
            $matrix = $times($outer, [cos($angle), sin($angle), -sin($angle), cos($angle), $element['x'], $element['y']]);
            $matrix = $times($matrix, [$element['scaleX'] ?? 1, 0, 0, $element['scaleY'] ?? 1, 0, 0]);
            $matrix = ($element['flipX'] ?? false) ? $times($matrix, [-1, 0, 0, 1, $w, 0]) : $matrix;
            $element['type'] === 'group'
                ? $flatten($element['elements'], $matrix, $opacity * ($element['opacity'] ?? 1))
                : $flat[] = [$element, $matrix, $opacity * ($element['opacity'] ?? 1)];
        }
    };
    $flatten($document['pages'][0]['elements'], [1, 0, 0, 1, 0, 0], 1);
    $page = $paint(['#ffffff'], $document['pages'][0]['background'], 1);
    $readings = [];
    foreach ($flat as $index => [$element, $m]) {
        [$cx, $cy] = [$m[0] * $element['width'] / 2 + $m[2] * $element['height'] / 2 + $m[4], $m[1] * $element['width'] / 2 + $m[3] * $element['height'] / 2 + $m[5]];
        $under = $page;
        foreach (array_slice($flat, 0, $index) as [$layer, $n, $opacity]) {
            $det = $n[0] * $n[3] - $n[1] * $n[2];
            [$dx, $dy] = [$cx - $n[4], $cy - $n[5]];
            [$x, $y] = [($n[3] * $dx - $n[2] * $dy) / $det, ($n[0] * $dy - $n[1] * $dx) / $det];
            if ($x >= 0 && $x <= $layer['width'] && $y >= 0 && $y <= $layer['height']) {
                $under = match ($layer['type']) {
                    'image' => null, 'rect' => $paint($under, $layer['fill'], $opacity), 'chart' => $data($under, $layer['chart']['style']['background'], $opacity),
                    'table' => $data($under, $layer['table'][$y <= TABLE_ROW ? 'headerFill' : 'cellFill'], $opacity), default => $under,
                };
            }
        }
        if ($element['type'] === 'text') {
            $readings[$element['id']] = ['color' => $element['fill'], 'sobre' => $under];
        } elseif ($element['type'] === 'table') {
            foreach (['textColor' => 'cellFill', 'headerColor' => 'headerFill'] as $text => $fill) {
                $readings[$element['id'].'.'.$text] = ['color' => $element['table'][$text], 'sobre' => $paint($under, $element['table'][$fill], 1)];
            }
        }
    }

    return $readings;
}

test('ningún texto deja de leerse, empeora ni cambia sobre una foto, y reaplicar el kit no cambia nada', function () {
    // Generador propio: ninguna otra llamada altera la serie.
    $random = new Randomizer(new Mt19937(20261222));
    $hex = fn (): string => sprintf('#%06x', $random->getInt(0, 0xFFFFFF));
    $of = fn (array $options): mixed => $options[$random->getInt(0, count($options) - 1)];
    $table = ['textColor' => '#111827', 'headerFill' => '#7c3aed', 'headerColor' => '#ffffff', 'cellFill' => '#ffffff', 'borderColor' => '#cbd5e1'];
    $grays = array_map(fn (int $level): string => sprintf('#%1$02x%1$02x%1$02x', $level), range(0, 255, 5));
    $read = $photos = $faint = 0;
    foreach (range(1, 1800) as $case) {
        $kit = fn (): array => ['palette' => [$of(['#ffffff', '#0b1120', '#fff7ed', $hex()]), $hex(), $of(['#111111', '#f8fafc', $hex()])]];
        $reference = $of([StudioService::SAMPLE_KIT, $kit(), $kit()]);
        $color = fn (): string => $of([...$reference['palette'], '#ffffff', '#000000', '#111827', $hex()]);
        $id = 0;
        $layer = function (int $depth) use (&$layer, &$id, $random, $of, $color, $table): array {
            $type = $of(['image', 'image', 'veil', 'veil', 'rect', 'text', 'text', 'text', 'table', 'chart', ...($depth < 2 ? ['group', 'group'] : [])]);
            $box = [$random->getInt(-100, 700), $random->getInt(-100, 700), $random->getInt(200, 900), $random->getInt(60, 700)];
            $extra = ['rotation' => $of([0, 0, 0, 90, 180, $random->getInt(-360, 360)]), 'scaleX' => $of([1, 1, 0.5, 1.7]), 'scaleY' => $of([1, 1, 0.6, 1.4]), 'flipX' => $of([false, false, true])] + match ($type) {
                'group' => ['opacity' => $of([1, 1, 0.8]), 'elements' => array_map(fn (): array => $layer($depth + 1), range(1, $random->getInt(1, 4)))],
                'veil' => $of([['fill' => $color(), 'opacity' => $random->getInt(1, 19) / 20], ['fill' => $color().sprintf('%02x', $random->getInt(1, 254))], ['fill' => safetyGradient($color().'00', $color().$of(['', 'cc']))]]),
                'table' => ['table' => ['rows' => [['Mes', 'Ventas'], ['Enero', '10']], 'header' => true] + array_replace($table, $random->getInt(0, 1) ? [] : [$random->pickArrayKeys($table, 1)[0] => $color()], $random->getInt(0, 3) ? [] : ['cellFill' => $of(['#ffffff00', '#ffffff80'])])],
                'chart' => ['chart' => ['options' => ['kind' => 'column'], 'style' => ['background' => $of(['#ffffff', $color()]), 'text_color' => '#111827', 'axis_color' => '#64748b', 'grid_color' => '#e2e8f0']]],
                'image' => [],
                default => ['fill' => $color()],
            };

            return safetyLayer('capa_'.(++$id), $type === 'veil' ? 'rect' : $type, $box, $extra);
        };
        $document = safetyDocument($color(), array_map(fn (): array => $layer(0), range(1, $random->getInt(3, 7))));
        if ($random->getInt(0, 4) === 0) {
            $document['pages'][0]['background'] = safetyGradient($color(), $color());
        }
        $target = $kit();
        ['document' => $result] = ($this->identity)($document, $reference, $target);
        $after = safetyReadings($result);
        $trace = "caso $case: ".json_encode([$reference['palette'], $target['palette'], $document['pages'][0], $result['pages'][0]]);
        // La mitad de las capas con papeles, como un diseño de plantilla al que se le han añadido otras a mano.
        $themed = ['theme' => ['palette' => [$color(), $color(), $color(), $color()]]] + StudioAutomation::visit($document, fn (array $element): array => is_string($element['fill'] ?? null) && $random->getInt(0, 1)
            ? ['theme' => ['fill' => ['slot' => $of(['ink', 'accent', 'paper', 'pop']), 'value' => $element['fill']]]] + $element : $element);
        foreach (['sin papeles' => $result, 'con papeles' => ($this->identity)($themed, $reference, $target)['document']] as $kind => $applied) {
            ($this->identity)($applied, $target, $target)['changed'] === false || $this->fail("Reaplicar el kit cambia el diseño $kind. $trace");
        }
        foreach (safetyReadings($document) as $name => ['color' => $old, 'sobre' => $before]) {
            ['color' => $new, 'sobre' => $now] = $after[$name];
            if ($before === null) {
                $photos++;
                $new === $old || $this->fail("$name cambia sobre una foto, de $old a $new. $trace");

                continue;
            }
            $worst = fn (string $color, array $surfaces): float => min(array_map(fn (string $surface): float => StudioTemplatePalette::contrast($color, $surface), $surfaces));
            if ($before !== [] && [$new, $now] !== [$old, $before] && array_all($before, fn (string $surface): bool => StudioTemplatePalette::contrast($old, $surface) < 3)) {
                // Lo que ya se leía mal se corrige si hay con qué; el texto de una tabla, al menos, no empeora.
                $best = max(array_map(fn (string $color): float => $worst($color, $now), [...$target['palette'], '#000000', '#ffffff']));
                $faint++;
                $best < 3 || $worst($new, $now) >= (str_contains($name, '.') ? $worst($old, $before) : 3) || $this->fail("$name se leía mal y sigue así: $new sobre ".implode(' ', $now).". $trace");
            }
            // Sobre un degradado puede no existir un color que se lea en todas sus paradas.
            $needed = array_intersect_key($now, array_filter($before, fn (string $surface): bool => StudioTemplatePalette::contrast($old, $surface) >= 3));
            $possible = array_any($grays, fn (string $gray): bool => array_all($needed, fn (string $surface): bool => StudioTemplatePalette::contrast($gray, $surface) >= 3.5));
            foreach ($possible ? $before : [] as $stop => $surface) {
                if (StudioTemplatePalette::contrast($old, $surface) >= 4.5) {
                    $read++;
                    $contrast = StudioTemplatePalette::contrast($new, $now[$stop]);
                    $contrast >= 3 || $this->fail("$name ($new sobre {$now[$stop]}) baja a $contrast. $trace");
                }
            }
        }
    }

    expect($read)->toBeGreaterThan(3500)->and($photos)->toBeGreaterThan(200)->and($faint)->toBeGreaterThan(300);
});
