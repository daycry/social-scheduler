<?php

use App\Models\Brand;
use App\Models\User;
use App\Services\Studio\StudioAutomation;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioKitSubstitution;
use App\Services\Studio\StudioService;
use App\Services\Studio\StudioTemplatePalette;
use App\Services\Studio\StudioTemplates;
use App\Services\Studio\StudioTemplateTheme;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->actingAs($this->user);
    $this->studio = app(StudioService::class);
});

/** Crea un diseño desde una plantilla de sistema con el kit que tenga la marca en ese momento. */
function designFromTemplate(object $test, string $key, array $extra = [])
{
    return $test->studio->create($test->user, $test->brand, ['name' => $key,
        'document' => app(StudioTemplates::class)->document($test->user, $test->brand, $key)] + $extra);
}

/** Valores que han recibido las capas, sin identificadores. */
function themedValues(array $document): array
{
    $clean = fn (array $elements): array => array_map(fn (array $element) => array_diff_key($element, ['id' => true]), $elements);

    return array_map(fn (array $page) => ['background' => $page['background'], 'elements' => $clean($page['elements'])], $document['pages']);
}

const DARK_KIT = ['palette' => ['#04060f', '#00ff88', '#ff2d9b', '#ffffff'], 'fonts' => ['Space Grotesk', 'Inter']];
const LIGHT_KIT = ['palette' => ['#ffffff', '#2563eb', '#111111'], 'fonts' => ['Montserrat', 'DM Sans']];

test('cambiar de kit y reaplicarlo equivale a crear el diseño con el kit nuevo', function (array $from, array $to) {
    if ($from !== []) {
        $this->studio->updateKit($this->user, $this->brand, $from);
    }
    $designs = array_map(fn (string $key) => designFromTemplate($this, $key), ['versus-feed', 'neon-feed', 'editorial-historia', 'oferta-historia', 'suizo-agenda']);
    $this->studio->updateKit($this->user, $this->brand, $to);
    foreach ($designs as $design) {
        $key = $design->name;
        $response = $this->postJson('/studio/designs/'.$design->uuid.'/apply-kit', ['revision' => 1])->assertOk()
            ->assertJsonPath('kit.changed', true);
        $expected = app(StudioTemplates::class)->document($this->user, $this->brand, $key);
        expect(themedValues($response->json('design.document')))->toEqual(themedValues($expected), $key);
    }
})->with([
    'de oscuro a claro' => [DARK_KIT, LIGHT_KIT],
    'de claro a oscuro' => [LIGHT_KIT, DARK_KIT],
    'sin kit al crear' => [[], LIGHT_KIT],
]);

test('duplicar, guardar como plantilla, usarla, crear variantes y cambiar de tamaño conservan los roles de tema', function () {
    $design = designFromTemplate($this, 'editorial-feed');
    $url = '/studio/designs/'.$design->uuid;
    $size = ['width' => 1080, 'height' => 1080];
    $template = $this->postJson($url.'/template', ['revision' => 1])->assertCreated()->json('design');
    $copies = [
        'duplicado' => $this->studio->duplicate($this->user, $design)->uuid,
        'plantilla' => $template['id'],
        'instancia' => $this->postJson('/studio/designs/'.$template['id'].'/instantiate', ['revision' => 1])->assertCreated()->json('design.id'),
        'variante' => $this->postJson($url.'/variants', ['revision' => 1, 'variants' => [$size]])->assertCreated()->json('designs.0.id'),
    ];
    $this->studio->updateKit($this->user, $this->brand, DARK_KIT);
    foreach ($copies as $name => $id) {
        $page = $this->postJson('/studio/designs/'.$id.'/apply-kit', ['revision' => 1])->assertOk()->json('design.document.pages.0');
        $title = collect($page['elements'])->firstWhere('name', 'Titular');
        expect([$page['background'], $title['fill'], $title['fontFamily']])->toBe(['#04060f', '#ffffff', 'Space Grotesk'], $name);
    }
    $resized = $this->postJson($url.'/resize', ['revision' => 1] + $size)->assertOk()->json('design');
    $this->postJson($url.'/apply-kit', ['revision' => $resized['revision']])->assertOk()->assertJsonPath('design.document.pages.0.background', '#04060f');
});

test('usar una plantilla y crear variantes con la identidad de marca reaplican los roles', function () {
    $template = designFromTemplate($this, 'versus-feed', ['is_template' => true]);
    $this->studio->updateKit($this->user, $this->brand, DARK_KIT);
    $expected = themedValues(app(StudioTemplates::class)->document($this->user, $this->brand, 'versus-feed'));
    $url = '/studio/designs/'.$template->uuid;
    $instance = $this->postJson($url.'/instantiate', ['revision' => 1, 'apply_brand_kit' => true])->assertCreated()->assertJsonPath('kit.changed', true);
    expect(themedValues($instance->json('design.document')))->toEqual($expected);
    $variants = $this->postJson($url.'/variants', ['revision' => 1, 'apply_brand_kit' => true, 'variants' => [['width' => 1080, 'height' => 1350]]])
        ->assertCreated()->assertJsonPath('kit.changed', true);
    expect(themedValues($variants->json('designs.0.document')))->toEqual($expected);
});

test('aplicar una identidad que no cambia nada lo dice y no crea una revisión', function () {
    $this->studio->updateKit($this->user, $this->brand, LIGHT_KIT);
    $design = designFromTemplate($this, 'editorial-feed');
    $this->postJson('/studio/designs/'.$design->uuid.'/apply-kit', ['revision' => 1])->assertOk()
        ->assertJsonPath('kit', ['changed' => false, 'kept_fonts' => 0])->assertJsonPath('design.revision', 1);
    expect($design->revisions()->count())->toBe(1);
});

test('aplicar la identidad avisa de los textos donde la fuente no cabe', function () {
    $design = designFromTemplate($this, 'versus-historia');
    $document = $design->document;
    $index = array_search('Opción B', array_column($document['pages'][0]['elements'], 'name'), true);
    $document['pages'][0]['elements'][$index]['width'] = 330;
    $this->studio->update($this->user, $design, ['revision' => 1, 'name' => 'Estrecho', 'document' => $document]);
    $this->studio->updateKit($this->user, $this->brand, ['fonts' => ['Unbounded']]);
    $this->postJson('/studio/designs/'.$design->uuid.'/apply-kit', ['revision' => 2])->assertOk()
        ->assertJsonPath('kit', ['changed' => true, 'kept_fonts' => 1])
        ->assertJsonPath('design.document.pages.0.elements.'.$index.'.fontFamily', 'Bebas Neue');
});

test('sin colores ni fuentes elegidos no se aplica la identidad de muestra', function () {
    $this->studio->updateKit($this->user, $this->brand, ['voice' => 'Cercana']);
    $design = designFromTemplate($this, 'editorial-feed');
    $this->postJson('/studio/designs/'.$design->uuid.'/apply-kit', ['revision' => 1])->assertUnprocessable()->assertJsonValidationErrors('apply_brand_kit');
});

test('un diseño sin roles conserva la lectura de sus textos y figuras al cambiar de kit', function (array $from, array $to) {
    $this->studio->updateKit($this->user, $this->brand, $from);
    [$first, $second, $third] = $from['palette'];
    $layer = fn (string $id, string $type, array $box, string|array $fill, array $extra = []) => ['id' => $id, 'type' => $type, 'x' => $box[0], 'y' => $box[1],
        'width' => $box[2], 'height' => $box[3]] + (is_array($fill) ? $fill : ['fill' => $fill] + $extra);
    $text = fn (string $value, int $size) => ['text' => $value, 'fontFamily' => $from['fonts'][0], 'fontSize' => $size, 'fontWeight' => 700];
    $document = StudioDocument::blank(1080, 1080);
    $document['pages'][0]['background'] = $first;
    $document['pages'][0]['elements'] = [
        $layer('title', 'text', [60, 60, 700, 120], $third, $text('Titular de marca', 80)),
        $layer('block', 'rect', [0, 400, 1080, 300], $second),
        $layer('inside', 'text', [60, 500, 700, 80], $first, $text('Sobre el bloque', 60)),
        $layer('group', 'group', [100, 800, 400, 200], ['elements' => [
            $layer('card', 'rect', [0, 0, 400, 200], $third),
            $layer('label', 'text', [20, 60, 360, 60], $first, $text('Etiqueta', 40)),
        ]]),
    ];
    $design = $this->studio->create($this->user, $this->brand, ['name' => 'Sin roles', 'document' => $document]);
    $this->studio->updateKit($this->user, $this->brand, $to);
    $page = $this->postJson('/studio/designs/'.$design->uuid.'/apply-kit', ['revision' => 1])->assertOk()->json('design.document.pages.0');
    [$title, $block, $inside, $group] = $page['elements'];
    $contrast = StudioTemplatePalette::contrast(...);
    expect($contrast($title['fill'], $page['background']))->toBeGreaterThanOrEqual(4.5)
        ->and($contrast($block['fill'], $page['background']))->toBeGreaterThanOrEqual(1.3)
        ->and($contrast($inside['fill'], $block['fill']))->toBeGreaterThanOrEqual(4.5)
        ->and($contrast($group['elements'][1]['fill'], $group['elements'][0]['fill']))->toBeGreaterThanOrEqual(4.5)
        ->and($page['background'])->toBe($to['palette'][0]);
})->with([
    'de oscuro a claro' => [['palette' => ['#04060f', '#00ff88', '#ffffff'], 'fonts' => ['Inter']], ['palette' => ['#ffffff', '#ffe600', '#f4f4f4'], 'fonts' => ['Unbounded']]],
    'de claro a oscuro' => [['palette' => ['#ffffff', '#1d4ed8', '#111111'], 'fonts' => ['Inter']], ['palette' => ['#101010', '#141414', '#222222'], 'fonts' => ['Caveat']]],
]);

test('un diseño sin roles creado antes de elegir kit recibe los colores según su función', function () {
    $document = app(StudioTemplates::class)->document($this->user, $this->brand, 'editorial-feed');
    unset($document['theme'], $document['pages'][0]['theme']);
    foreach ($document['pages'][0]['elements'] as &$element) {
        unset($element['theme']);
    }
    unset($element);
    $design = $this->studio->create($this->user, $this->brand, ['name' => 'Anterior', 'document' => $document]);
    $this->studio->updateKit($this->user, $this->brand, LIGHT_KIT);
    $page = $this->postJson('/studio/designs/'.$design->uuid.'/apply-kit', ['revision' => 1])->assertOk()->assertJsonPath('kit.changed', true)->json('design.document.pages.0');
    $layers = collect($page['elements'])->keyBy('name');
    expect($page['background'])->toBe('#ffffff')
        ->and($layers['Titular']['fill'])->toBe('#111111')
        ->and($layers['Titular']['fontFamily'])->toBe('Montserrat')
        ->and($layers['Apoyo']['fontFamily'])->toBe('DM Sans')
        ->and($layers['Llamada a la acción']['fill'])->toBe('#2563eb');
});

test('un color cambiado a mano sobrevive a la identidad de marca', function () {
    $design = designFromTemplate($this, 'editorial-feed');
    $document = $design->document;
    $index = array_search('Titular', array_column($document['pages'][0]['elements'], 'name'), true);
    $document['pages'][0]['elements'][$index]['fill'] = '#7a0019';
    $this->studio->update($this->user, $design, ['revision' => 1, 'name' => 'Retocado', 'document' => $document]);
    $this->studio->updateKit($this->user, $this->brand, LIGHT_KIT);
    $this->postJson('/studio/designs/'.$design->uuid.'/apply-kit', ['revision' => 2])->assertOk()
        ->assertJsonPath('design.document.pages.0.elements.'.$index.'.fill', '#7a0019')
        ->assertJsonPath('design.document.pages.0.background', '#ffffff');
});

/** Quita los papeles de tema: así son los diseños hechos a mano y los anteriores a las plantillas con identidad. */
function withoutThemes(array $node): array
{
    unset($node['theme']);
    foreach (['pages', 'elements'] as $children) {
        if (isset($node[$children])) {
            $node[$children] = array_map(withoutThemes(...), $node[$children]);
        }
    }

    return $node;
}

test('reaplicar el mismo kit no cambia ninguna plantilla, con papeles o sin ellos', function (array $to) {
    $apply = fn (array $document, array $reference, array $kit): array => app(StudioAutomation::class)->applyKit($this->user, $this->brand, $document, $reference, $kit);
    foreach (app(StudioTemplates::class)->all() as $template) {
        foreach ([[], ['palette' => ['#264653', '#2a9d8f', '#e9c46a', '#f4a261', '#e76f51']], ['palette' => ['#16a34a']], ['palette' => ['#000000', '#ffffff']]] as $from) {
            $document = StudioTemplateTheme::apply($template['document'], $from, [])['document'];
            foreach (['con papeles' => $document, 'sin papeles' => withoutThemes($document)] as $kind => $original) {
                $first = $apply($original, $from ?: StudioService::SAMPLE_KIT, $to)['document'];
                expect($apply($first, $to, $to)['document'])->toEqual($first, $template['key'].' '.$kind.' '.json_encode($from));
            }
        }
    }
})->with([
    'claro' => [['palette' => ['#ffffff', '#2563eb', '#111111']]], 'colores de muestra' => [['palette' => StudioService::SAMPLE_KIT['palette']]],
    'blanco y negro' => [['palette' => ['#000000', '#ffffff']]], 'un color' => [['palette' => ['#16a34a']]],
]);

/** Diseño hecho a mano con la marca azul marino y un aviso morado que no es de la marca. */
function navyDesign(array $extra = []): array
{
    $document = StudioDocument::blank(1080, 1080);
    $document['pages'][0]['elements'] = array_map(fn (array $layer): array => $layer + ['x' => 80, 'width' => 900, 'height' => 80, 'fontSize' => 40], [
        ['id' => 'franja', 'type' => 'rect', 'y' => 0, 'fill' => '#f97316'],
        ['id' => 'titular', 'type' => 'text', 'text' => 'Titular', 'y' => 300, 'fill' => '#111827'],
        ['id' => 'aviso', 'type' => 'text', 'text' => 'Aviso', 'y' => 500, 'fill' => '#7d08c6'],
        ...$extra,
    ]);
    $document['pages'][0]['elements'][0] = array_diff_key($document['pages'][0]['elements'][0], ['fontSize' => true]);

    return $document;
}

test('un color puesto a mano no se pierde al cambiar de marca, tenga los colores que tenga', function () {
    $this->studio->updateKit($this->user, $this->brand, ['palette' => ['#0b1120', '#f97316', '#ffffff']]);
    $design = $this->studio->create($this->user, $this->brand, ['name' => 'A mano', 'document' => navyDesign()]);
    $expected = [[['#16a34a'], '#16a34a'], [['#000000', '#ffffff'], '#000000'], [['#ffffff', '#2563eb', '#111111'], '#111111'], [['#0b1120', '#f97316', '#ffffff'], '#ffffff']];
    foreach ($expected as $index => [$palette, $band]) {
        $this->studio->updateKit($this->user, $this->brand, ['palette' => $palette]);
        $url = '/studio/designs/'.$design->uuid.'/apply-kit';
        $response = $this->postJson($url, ['revision' => $index + 1])->assertOk()->assertJsonPath('kit.changed', true)->assertJsonPath('design.revision', $index + 2);
        $elements = collect($response->json('design.document.pages.0.elements'))->keyBy('id');
        expect([$elements['aviso']['theme']['fill']['color'] ?? $elements['aviso']['fill'], $elements['franja']['theme']['fill']['color'] ?? $elements['franja']['fill']])->toBe(['#7d08c6', $band], implode(' ', $palette));
        $this->postJson($url, ['revision' => $index + 2])->assertOk()->assertJsonPath('kit.changed', false)->assertJsonPath('design.revision', $index + 2);
    }
});

test('un color puesto a mano después de aplicar un kit en blanco y negro sobrevive al reaplicarlo y a la marca siguiente', function () {
    $document = navyDesign();
    $document['pages'][0]['elements'][0]['fill'] = '#7c3aed';
    $document['pages'][0]['elements'][2]['fill'] = '#111827';
    $design = $this->studio->create($this->user, $this->brand, ['name' => 'De muestra', 'document' => $document]);
    $url = '/studio/designs/'.$design->uuid.'/apply-kit';
    $this->studio->updateKit($this->user, $this->brand, ['palette' => ['#000000', '#ffffff']]);
    $edited = $this->postJson($url, ['revision' => 1])->assertOk()->json('design.document');
    $edited['pages'][0]['elements'][2]['fill'] = '#7d08c6';
    $this->studio->update($this->user, $design->fresh(), ['revision' => 2, 'name' => 'Retocado', 'document' => $edited]);
    $this->postJson($url, ['revision' => 3])->assertOk()->assertJsonPath('kit.changed', false);
    $this->studio->updateKit($this->user, $this->brand, LIGHT_KIT);
    $elements = $this->postJson($url, ['revision' => 3])->assertOk()->json('design.document.pages.0.elements');

    // El blanco y negro no tiene acento: la franja pasó a ser de tinta, y así sigue.
    expect(array_column($elements, 'fill'))->toBe(['#111111', '#111111', '#7d08c6']);
});

test('el blanco de un diseño de la marca no cambia si el kit nuevo tiene menos colores', function () {
    $document = navyDesign();
    $document['pages'][0]['elements'][1]['fill'] = '#0b1120';
    $page = StudioKitSubstitution::apply($document, ['palette' => ['#0b1120', '#f97316', '#ffffff']], ['palette' => ['#000000', '#ffffff']])['document']['pages'][0];

    expect($page['background'])->toBe('#ffffff')->and(array_column($page['elements'], 'fill'))->toBe(['#ffffff', '#000000', '#7d08c6']);
});

test('un vivo de la marca anterior se queda si el kit nuevo no tiene un acento que ponerle', function () {
    $document = navyDesign();
    $document['pages'][0]['background'] = '#0b1120';
    $document['pages'][0]['elements'][1]['fill'] = '#ffffff';
    $page = StudioKitSubstitution::apply($document, ['palette' => ['#0b1120', '#f97316', '#ffffff']], ['palette' => ['#16a34a']])['document']['pages'][0];

    expect($page['background'])->toBe('#16a34a')->and(array_column($page['elements'], 'fill'))->toBe(['#f97316', '#ffffff', '#7d08c6']);
});

test('una tabla añadida después de aplicar el kit recibe la marca al reaplicarlo', function () {
    $this->studio->updateKit($this->user, $this->brand, LIGHT_KIT);
    $design = $this->studio->create($this->user, $this->brand, ['name' => 'Con tabla', 'document' => navyDesign()]);
    $url = '/studio/designs/'.$design->uuid.'/apply-kit';
    $edited = $this->postJson($url, ['revision' => 1])->assertOk()->json('design.document');
    $edited['pages'][0]['elements'][] = dataDocument()['pages'][0]['elements'][0];
    $this->studio->update($this->user, $design->fresh(), ['revision' => 2, 'name' => 'Con tabla', 'document' => $edited]);

    $this->postJson($url, ['revision' => 3])->assertOk()->assertJsonPath('design.document.pages.0.elements.3.table.headerFill', '#2563eb');
    $this->postJson($url, ['revision' => 4])->assertOk()->assertJsonPath('kit.changed', false);
});

test('el documento recuerda el kit aplicado y rechaza un recuerdo mal formado', function () {
    $this->studio->updateKit($this->user, $this->brand, ['palette' => ['#000000', '#ffffff']]);
    $design = $this->studio->create($this->user, $this->brand, ['name' => 'Recuerdo', 'document' => navyDesign()]);
    $document = $this->postJson('/studio/designs/'.$design->uuid.'/apply-kit', ['revision' => 1])->assertOk()->json('design.document');
    expect($document['kit'])->toBe(['palette' => ['#000000', '#ffffff'], 'roles' => ['#ffffff', '#f97316', '#000000', '#f97316'], 'deduced' => true]);

    $create = fn (mixed $kit) => $this->postJson('/brands/'.$this->brand->uuid.'/studio/designs', ['name' => 'Recuerdo', 'document' => ['kit' => $kit] + $document]);
    $create($document['kit'])->assertCreated();
    foreach ([['palette' => []], ['palette' => ['rojo']], ['roles' => ['#000000']], ['roles' => ['#000000', '#f97316', '#ffffff', 'azul']], ['deduced' => 1], ['otro' => true]] as $change) {
        $create(array_replace($document['kit'], $change))->assertUnprocessable();
    }
    $create('kit')->assertUnprocessable();
});

test('el validador rechaza un tema que no puede reaplicarse', function (array $theme) {
    $document = app(StudioTemplates::class)->all()[0]['document'];
    $document['pages'][0]['elements'][2]['theme'] = $theme;
    $this->postJson('/brands/'.$this->brand->uuid.'/studio/designs', ['name' => 'Tema', 'document' => $document])->assertUnprocessable();
})->with([
    'propiedad' => [['text' => ['slot' => 'ink', 'value' => '#000000']]],
    'papel' => [['fill' => ['slot' => 'fondo', 'value' => '#000000']]],
    'sin valor' => [['fill' => ['slot' => 'ink']]],
    'contraste sin mínimo' => [['fill' => ['slot' => 'ink', 'on' => 'paper', 'value' => '#000000']]],
    'fuente' => [['font' => ['role' => 'display', 'family' => 'Inter', 'weight' => 400, 'size' => 40]]],
]);

test('los roles de un documento sin tema no rompen la reaplicación', function () {
    $document = app(StudioTemplates::class)->all()[0]['document'];
    unset($document['theme']);
    $design = $this->studio->create($this->user, $this->brand, ['name' => 'Capa pegada', 'document' => $document]);
    $this->studio->updateKit($this->user, $this->brand, LIGHT_KIT);
    $this->postJson('/studio/designs/'.$design->uuid.'/apply-kit', ['revision' => 1])->assertOk();
    expect(StudioTemplateTheme::follows(['fill' => '#111111', 'theme' => ['fill' => ['slot' => 'ink', 'value' => '#111111']]], 'fill'))->toBeTrue();
});

/** Documento con una tabla, un gráfico y un conector recién insertados en el editor. */
function dataDocument(): array
{
    $document = StudioDocument::blank(1080, 1080);
    $document['pages'][0]['background'] = '#ffffff';
    $chart = ['binding' => ['dataset' => ['id' => '0190a5c0-0000-7000-8000-000000000001', 'revision' => 1, 'sha256' => str_repeat('a', 64)], 'category_column' => 'mes', 'series_columns' => ['ventas', 'visitas']]];
    $document['pages'][0]['elements'] = [
        ['id' => 'tabla', 'type' => 'table', 'x' => 0, 'y' => 0, 'width' => 900, 'height' => 200, 'table' => ['rows' => [['Mes', 'Ventas'], ['Enero', '10']], 'header' => true, 'cellFill' => '#00000000']],
        ['id' => 'grafico', 'type' => 'chart', 'x' => 0, 'y' => 300, 'width' => 900, 'height' => 400, 'chart' => $chart],
        ['id' => 'conector', 'type' => 'connector', 'x' => 0, 'y' => 800, 'width' => 300, 'height' => 0, 'points' => [[0, 0], [300, 0]], 'fill' => '#00000000', 'stroke' => '#7c3aed', 'strokeWidth' => 4],
    ];

    return $document;
}

/** El gráfico necesita un conjunto de datos guardado; el resto se puede crear tal cual. */
function dataDocumentWithoutChart(array $document): array
{
    $document['pages'][0]['elements'] = array_values(array_filter($document['pages'][0]['elements'], fn (array $element) => $element['type'] !== 'chart'));

    return $document;
}

/** @return array{table: array, chart: array, stroke: string} */
function dataIdentity(array $document): array
{
    [$table, $chart, $connector] = $document['pages'][0]['elements'];

    return ['table' => $table['table'], 'chart' => $chart['chart'], 'stroke' => $connector['stroke']];
}

test('tablas, gráficos y conectores reciben la identidad y la cambian con ella', function () {
    $apply = fn (array $document, array $reference, array $kit) => StudioKitSubstitution::apply($document, $reference, $kit)['document'];
    $light = $apply(dataDocument(), [], LIGHT_KIT);
    ['table' => $table, 'chart' => $chart, 'stroke' => $stroke] = dataIdentity($light);

    expect($stroke)->toBe('#2563eb')
        ->and($table)->toMatchArray(['headerFill' => '#2563eb', 'headerColor' => '#ffffff', 'textColor' => '#111111', 'cellFill' => '#00000000'])
        ->and($chart['options']['kind'])->toBe('column')
        ->and($chart['options']['palette'][0])->toBe('#2563eb')
        ->and(count(array_unique($chart['options']['palette'])))->toBeGreaterThanOrEqual(6)
        ->and($chart['style'])->toMatchArray(['fontFamily' => 'DM Sans', 'text_color' => '#111111', 'background' => '#ffffff'])
        ->and($apply($light, LIGHT_KIT, LIGHT_KIT))->toBe($light);

    ['table' => $table, 'chart' => $chart, 'stroke' => $stroke] = dataIdentity($apply($light, LIGHT_KIT, DARK_KIT));
    expect($stroke)->toBe('#00ff88')
        ->and($table['headerFill'])->toBe('#00ff88')
        ->and($chart['options']['palette'][0])->toBe('#00ff88')
        ->and($chart['style']['fontFamily'])->toBe('Inter')
        ->and(StudioTemplatePalette::contrast($table['headerColor'], $table['headerFill']))->toBeGreaterThanOrEqual(4.5)
        ->and(StudioTemplatePalette::contrast($chart['style']['text_color'], $chart['style']['background']))->toBeGreaterThanOrEqual(4.5);
});

test('una tabla dentro de un diseño de plantilla sigue la marca aunque no tenga roles', function () {
    $this->studio->updateKit($this->user, $this->brand, LIGHT_KIT);
    $document = app(StudioTemplates::class)->document($this->user, $this->brand, 'editorial-feed');
    $document['pages'][0]['elements'][] = dataDocument()['pages'][0]['elements'][0];
    $design = $this->studio->create($this->user, $this->brand, ['name' => 'Con tabla', 'document' => $document]);
    $elements = $this->postJson('/studio/designs/'.$design->uuid.'/apply-kit', ['revision' => 1])->assertOk()->json('design.document.pages.0.elements');

    expect(end($elements)['table'])->toMatchArray(['headerFill' => '#2563eb', 'headerColor' => '#ffffff', 'textColor' => '#111111']);
});

test('un diseño con solo un fondo no lo cambia por el color de la tinta', function () {
    $document = StudioDocument::blank(400, 400);
    $document['pages'][0]['background'] = '#ffffff';

    expect(StudioKitSubstitution::apply($document, [], LIGHT_KIT)['document']['pages'][0]['background'])->toBe('#ffffff');
});

test('los colores por defecto del editor se traducen por función, no por el orden de la paleta elegida', function () {
    $document = dataDocument();
    $document['pages'][0]['elements'][0]['table'] += ['headerFill' => '#7c3aed', 'headerColor' => '#ffffff', 'textColor' => '#111827'];
    $document['pages'][0]['elements'][] = ['id' => 'titular', 'type' => 'text', 'x' => 0, 'y' => 900, 'width' => 900, 'height' => 80, 'text' => 'Tarifas', 'fontSize' => 56, 'fill' => '#111827'];
    $design = $this->studio->create($this->user, $this->brand, ['name' => 'Antes del kit', 'document' => dataDocumentWithoutChart($document)]);
    $this->studio->updateKit($this->user, $this->brand, ['palette' => ['#fff7ed', '#ea580c', '#1c1917', '#0f766e']]);
    $page = $this->postJson('/studio/designs/'.$design->uuid.'/apply-kit', ['revision' => 1])->assertOk()->json('design.document.pages.0');
    [$table, $connector, $title] = $page['elements'];

    expect($page['background'])->toBe('#fff7ed')
        ->and($title['fill'])->toBe('#1c1917')
        ->and($connector['stroke'])->toBe('#0f766e')
        ->and($table['table'])->toMatchArray(['headerFill' => '#0f766e', 'textColor' => '#1c1917']);
});

test('un diseño oscuro hecho con los colores por defecto sigue siendo oscuro', function () {
    $document = StudioDocument::blank(1080, 1080);
    $document['pages'][0]['background'] = '#111827';
    $document['pages'][0]['elements'] = [
        ['id' => 'titular', 'type' => 'text', 'x' => 90, 'y' => 90, 'width' => 900, 'height' => 80, 'text' => 'Tarifas', 'fontSize' => 56, 'fill' => '#ffffff'],
        ['id' => 'boton', 'type' => 'rect', 'x' => 90, 'y' => 500, 'width' => 400, 'height' => 90, 'fill' => '#7c3aed'],
    ];
    $page = StudioKitSubstitution::apply($document, StudioService::SAMPLE_KIT, ['palette' => ['#0b1120', '#f97316', '#ffffff']])['document']['pages'][0];

    expect($page['background'])->toBe('#0b1120')
        ->and(array_column($page['elements'], 'fill'))->toBe(['#ffffff', '#f97316']);
});
