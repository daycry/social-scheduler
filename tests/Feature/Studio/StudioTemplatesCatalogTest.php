<?php

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\BrandKit;
use App\Models\User;
use App\Services\Studio\StudioAssets;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioService;
use App\Services\Studio\StudioTemplatePalette;
use App\Services\Studio\StudioTemplates;
use App\Services\Studio\StudioTemplateTheme;
use App\Services\Studio\StudioTextFit;

test('el servidor valida los 42 documentos del catálogo compilado sin recursos externos', function () {
    $user = new User;
    $user->id = 1;
    $brand = new Brand;
    $brand->user_id = $user->id;
    $validator = app(StudioDocument::class);
    $catalog = app(StudioTemplates::class)->all();
    expect($catalog)->toHaveCount(42);
    expect(array_unique(array_column($catalog, 'name')))->toHaveCount(42);

    $ids = [];
    $pages = 0;
    foreach ($catalog as $template) {
        $source = $template['document'];
        expect($source['pages'])->toHaveCount($template['pages']);
        expect([$source['width'], $source['height']])->toBe([$template['width'], $template['height']]);
        expect($validator->validate($user, $brand, $source))->toBe($source, $template['key']);
        foreach ($source['pages'] as $page) {
            $pages++;
            $ids[] = $page['id'];
            expect(array_column($page['elements'], 'name'))->toContain('Titular', 'Apoyo');
            foreach ($page['elements'] as $element) {
                $ids[] = $element['id'];
                expect(array_intersect(['asset_id', 'font_id', 'url'], array_keys($element)))->toBeEmpty();
            }
        }
    }
    expect($pages)->toBe(53);
    expect(array_unique($ids))->toHaveCount(count($ids));
});

test('el servidor asigna las ranuras del kit con los mismos casos que el editor', function () {
    $fixtures = json_decode(file_get_contents(base_path('tests/Fixtures/studio-template-palettes.json')), true, flags: JSON_THROW_ON_ERROR);

    foreach ($fixtures['cases'] as $name => $case) {
        $roles = StudioTemplatePalette::resolve($fixtures['defaults'], $case['palette'], $case['darkPaper'] ?? null);
        expect($roles)->toBe($case['expected'], $name);
    }
});

test('un kit sin neutros se resuelve sin avisos de PHP', function () {
    set_error_handler(fn (int $level, string $message) => throw new ErrorException($message, 0, $level));
    try {
        $roles = StudioTemplatePalette::resolve(['#252017', '#8e431d', '#faf1dd', '#bd5b30'], ['#ff2d9b', '#bf0050']);
    } finally {
        restore_error_handler();
    }
    expect($roles['paper'])->toBe('#faf1dd');
});

test('el servidor aplica cada kit con el mismo resultado que el editor', function () {
    $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/studio/template-themes.json')), true, flags: JSON_THROW_ON_ERROR);
    $user = new User;
    $user->id = 1;
    $brand = new Brand;
    $brand->user_id = $user->id;
    $validator = app(StudioDocument::class);
    $lines = function (array $node, string $place): array {
        $value = fn (array $role): string => is_string($role['value']) ? $role['value'] : implode('|', $role['value']);

        return array_map(fn (string $path) => $place.'.'.$path.'='.$value($node['theme'][$path]), array_keys($node['theme'] ?? []));
    };

    foreach ($fixture['kits'] as $name => $kit) {
        foreach (app(StudioTemplates::class)->all() as $template) {
            ['document' => $document, 'kept_fonts' => $kept] = StudioTemplateTheme::apply($template['document'], $kit, array_column($fixture['private_fonts'], 'family'));
            expect($validator->validate($user, $brand, $document))->toBe($document, $template['key']);
            $values = [];
            foreach ($document['pages'] as $index => $page) {
                array_push($values, ...$lines($page, (string) $index));
                foreach ($page['elements'] as $position => $element) {
                    array_push($values, ...$lines($element, $index.'.'.$position));
                }
            }
            expect(substr(sha1(implode("\n", $values)), 0, 12).' '.$kept)->toBe($fixture['digests'][$name][$template['key']], $name.' · '.$template['key']);
        }
    }
});

test('el servidor ajusta el cuerpo de los textos con los mismos casos que el editor', function () {
    $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/studio/text-fit.json')), true, flags: JSON_THROW_ON_ERROR);
    foreach ($fixture['cases'] as $case) {
        expect(StudioTextFit::lines($case['text'], $case['width'], $case['original'], $case['size'], $case['spacing']))->toBe($case['lines'] ?? INF, $case['name'])
            ->and(StudioTextFit::size($case['text'], $case['width'], $case['original'], $case['replacement'], $case['size'], $case['spacing']))->toBe($case['fitted'], $case['name']);
    }
});

test('las fotos de muestra del servidor y del editor son las mismas', function () {
    preg_match_all("/^    '([a-z-]+)': \(\) => import/m", file_get_contents(resource_path('js/Studio/template-photos.js')), $matches);
    expect($matches[1])->toBe(StudioDocument::TEMPLATE_PHOTOS);
});

test('guardar solo un logotipo no convierte los colores de muestra en colores de la marca', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $logo = MediaAsset::factory()->for($user)->create(['kind' => 'image', 'status' => 'listo', 'width' => 100, 'height' => 100]);
    app(StudioAssets::class)->attach($user, $brand, $logo->id);
    $studio = app(StudioService::class);

    $kit = $studio->updateKit($user, $brand, ['logos' => [$logo->uuid]]);
    expect($kit)->toMatchArray(['palette' => ['#7c3aed', '#111827', '#ffffff'], 'fonts' => ['Arial'], 'logos' => [$logo->uuid]])
        ->and($studio->systemTemplateKit($user, $brand))->toBe([]);

    $studio->updateKit($user, $brand, ['palette' => ['#0b3d91']]);
    expect($studio->systemTemplateKit($user, $brand))->toBe(['palette' => ['#0b3d91']]);
    $studio->updateKit($user, $brand, ['voice' => 'Cercana']);
    expect($studio->systemTemplateKit($user, $brand))->toBe(['palette' => ['#0b3d91']])
        ->and($studio->kit($user, $brand))->toMatchArray(['palette' => ['#0b3d91'], 'fonts' => ['Arial'], 'voice' => 'Cercana']);
});

test('la migración olvida la identidad de muestra guardada sin elegirla y es reversible', function () {
    $user = User::factory()->create();
    $row = fn (array $values) => BrandKit::withoutUserScope()->create(['user_id' => $user->id, 'brand_id' => Brand::factory()->for($user)->create()->id, 'logos' => []] + $values);
    $sample = $row(['palette' => ['#7c3aed', '#111827', '#ffffff'], 'fonts' => ['Arial']]);
    $chosen = $row(['palette' => ['#7c3aed', '#111827'], 'fonts' => ['Arial', 'Inter']]);
    $migration = require database_path('migrations/2026_12_21_100000_make_brand_kit_identity_optional.php');

    $migration->up();
    expect($sample->fresh()->only(['palette', 'fonts']))->toBe(['palette' => null, 'fonts' => null])
        ->and($chosen->fresh()->only(['palette', 'fonts']))->toBe(['palette' => ['#7c3aed', '#111827'], 'fonts' => ['Arial', 'Inter']]);
    $migration->down();
    expect($sample->fresh()->only(['palette', 'fonts']))->toBe(['palette' => ['#7c3aed', '#111827', '#ffffff'], 'fonts' => ['Arial']]);
    $migration->up();
});
