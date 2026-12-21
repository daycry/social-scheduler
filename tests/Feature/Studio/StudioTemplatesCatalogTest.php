<?php

use App\Models\Brand;
use App\Models\User;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioTemplatePalette;
use App\Services\Studio\StudioTemplates;
use App\Services\Studio\StudioTemplateTheme;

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

test('la proyección de marca mantiene válido cada documento con tres kits', function (array $kit) {
    $user = new User;
    $user->id = 1;
    $brand = new Brand;
    $brand->user_id = $user->id;
    $validator = app(StudioDocument::class);
    $theme = new StudioTemplateTheme;

    foreach (app(StudioTemplates::class)->all() as $template) {
        $document = $theme->apply($template['document'], $template['kit'], $kit);
        expect($validator->validate($user, $brand, $document))->toBe($document, $template['key']);
        expect($document['pages'])->toHaveCount($template['pages']);
    }
})->with([
    'oscuro' => [['palette' => ['#203', '#e396', '#292932', '#fd7'], 'fonts' => ['Space Grotesk', 'DM Sans']]],
    'claro' => [['palette' => ['#fffff0', '#fac860', '#fff8ef', '#354c9b'], 'fonts' => ['Unbounded']]],
    'aipocalipsis' => [['palette' => ['#04060f', '#00ff88', '#ff2d9b', '#00d4ff', '#ff6b35', '#7b5ea7', '#ffffff']]],
]);
