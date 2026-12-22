<?php

use App\Models\Brand;
use App\Models\Studio\DesignExport;
use App\Models\Studio\StudioFont;
use App\Models\User;
use App\Services\Studio\StudioAvProcess;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioEditor;
use App\Services\Studio\StudioFonts;
use App\Services\Studio\StudioRenderResources;
use App\Services\Studio\StudioService;
use App\Services\Studio\StudioSharedFiles;
use Illuminate\Support\Facades\Storage;

test('studio font resolution matches the shared PHP and JS fixture', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/studio/font-resolution.json')), true, flags: JSON_THROW_ON_ERROR);
    $ids = [];
    // Insert in ID order so the generated IDs retain the fixture's order.
    foreach (collect($fixture['fonts'])->sortBy('id') as $entry) {
        $id = $entry['id'];
        unset($entry['id']);
        $ids[$id] = StudioFont::create($entry + ['brand_id' => $brand->id, 'user_id' => $user->id, 'name' => "Fixture $id",
            'mime' => 'font/woff2', 'format' => 'woff2', 'size' => 20, 'sha256' => str_repeat('a', 64),
            'source_sha256' => str_repeat('a', 64), 'disk' => 'local', 'path' => "fixture-$id.woff2"])->uuid;
    }

    foreach ($fixture['cases'] as $case) {
        $style = $case['style'];
        if (isset($style['font_id'])) {
            $style['font_id'] = $ids[$style['font_id']];
        }
        $document = StudioDocument::blank();
        $document['pages'][0]['elements'] = [['type' => 'text'] + $style];
        expect(app(StudioFonts::class)->resolvedIdsFromDocument($user->id, $brand->id, $document))
            ->toBe($case['id'] === null ? [] : [$ids[$case['id']]], $case['name']);
    }
});

test('studio render prepares both weights of a family and the chosen files only', function () {
    Storage::fake('local');
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $other = Brand::factory()->for($user)->create();
    $bytes = file_get_contents(base_path('tests/Fixtures/fonts/SpaceGrotesk-Variable.woff2'));
    $register = function (Brand $brand, int $weight, array $metadata = []) use ($user, $bytes): StudioFont {
        $path = "studio-fonts/{$user->id}/{$brand->id}/".str()->uuid().'.woff2';
        Storage::disk('local')->put($path, $bytes);

        return StudioFont::create($metadata + ['brand_id' => $brand->id, 'user_id' => $user->id, 'family' => 'Atlas', 'name' => "Atlas $weight",
            'weight' => $weight, 'style' => 'normal', 'mime' => 'font/woff2', 'format' => 'woff2', 'size' => strlen($bytes),
            'sha256' => hash('sha256', $bytes), 'source_sha256' => hash('sha256', $bytes), 'disk' => 'local', 'path' => $path]);
    };
    $light = $register($brand, 300);
    $heavy = $register($brand, 800);
    $middle = $register($brand, 700);
    $register($brand, 300);
    $archive = $register($brand, 500, ['archived_at' => now()]);
    $register($other, 500);
    $text = ['type' => 'text', 'fontFamily' => 'Atlas'];
    $document = StudioDocument::blank();
    $document['pages'][0]['elements'] = [
        $text + ['fontWeight' => 300],
        ['type' => 'group', 'elements' => [$text + ['fontWeight' => 800]]],
        $text + ['fontWeight' => 500],
        $text + ['fontWeight' => 800, 'font_id' => $archive->uuid],
    ];
    $result = app(StudioRenderResources::class)->prepare($user, $brand, $document, ['page_1'], [], 'studio-previews/'.$user->id.'/'.str()->uuid());
    $expected = [$light->uuid, $heavy->uuid, $middle->uuid, $archive->uuid];
    expect(array_column($result['fonts'], 'id'))->toEqualCanonicalizing($expected)
        ->and(array_column($result['fonts'], 'weight'))->toEqualCanonicalizing([300, 800, 700, 500]);
    expect(array_column(app(StudioFonts::class)->neededFor($user, $brand, $document), 'id'))->toEqualCanonicalizing($expected);

    $export = new DesignExport(['user_id' => $user->id, 'brand_id' => $brand->id]);
    $metadata = (new ReflectionMethod(StudioAvProcess::class, 'metadata'))->invoke(app(StudioAvProcess::class), $export, $document);
    expect(array_column($metadata['fonts'], 'id'))->toEqualCanonicalizing($expected);
});

test('studio editor can load a weight older than one catalog page and share the resolved file', function () {
    Storage::fake('local');
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $bytes = file_get_contents(base_path('tests/Fixtures/fonts/SpaceGrotesk-Variable.woff2'));
    $path = "studio-fonts/{$user->id}/{$brand->id}/font.woff2";
    Storage::disk('local')->put($path, $bytes);
    $font = StudioFont::create(['brand_id' => $brand->id, 'user_id' => $user->id, 'family' => 'Atlas', 'name' => 'Atlas 300',
        'weight' => 300, 'style' => 'normal', 'mime' => 'font/woff2', 'format' => 'woff2', 'size' => strlen($bytes),
        'sha256' => hash('sha256', $bytes), 'source_sha256' => hash('sha256', $bytes), 'disk' => 'local', 'path' => $path]);
    foreach (range(1, 21) as $index) {
        $font->replicate()->fill(['family' => "Other $index"])->save();
    }
    $document = StudioDocument::blank();
    $document['pages'][0]['elements'] = [['id' => 'title', 'type' => 'text', 'x' => 0, 'y' => 0, 'width' => 200, 'height' => 60,
        'text' => 'Family weight', 'fontFamily' => $font->family, 'fontWeight' => 300]];
    $design = app(StudioService::class)->create($user, $brand, ['name' => 'Font sharing', 'document' => $document]);
    $identity = app(StudioEditor::class)->identityProps($user, $brand);
    expect(array_column($identity['fonts'], 'id'))->toContain($font->uuid);
    expect(app(StudioSharedFiles::class)->font($user, $design, 'viewer', $font->uuid, request())->getStatusCode())->toBe(200);
});
