<?php

use App\Mcp\Tools\CreateDesign;
use App\Mcp\Tools\UpdateDesign;
use App\Models\Brand;
use App\Models\Studio\DesignExport;
use App\Models\Studio\StudioFont;
use App\Models\User;
use App\Services\Studio\StudioAvLifecycle;
use App\Services\Studio\StudioAvStore;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

test('Studio FontLibrary families validate without uploads and are advertised by both MCP tools', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $document = StudioDocument::blank();
    $document['pages'][0]['elements'] = [[
        'id' => 'text', 'type' => 'text', 'text' => 'Tipografía', 'x' => 0, 'y' => 0, 'width' => 300, 'height' => 80,
    ]];
    $validator = app(StudioDocument::class);
    foreach (['Inter' => 100, 'Lora' => 700, 'DM Serif Display' => 900] as $family => $weight) {
        $document['pages'][0]['elements'][0]['fontFamily'] = $family;
        $document['pages'][0]['elements'][0]['fontWeight'] = $weight;
        $validator->validate($user, $brand, $document);
    }
    $document['pages'][0]['elements'][0]['fontWeight'] = 1000;
    expect(fn () => $validator->validate($user, $brand, $document))->toThrow(ValidationException::class);
    foreach ([CreateDesign::class, UpdateDesign::class] as $tool) {
        expect(app($tool)->description())->toContain('Inter (100–900)', 'Lora (400–700)', 'DM Serif Display (400)');
    }
});

test('the font precedence migration invalidates existing renders for brands with overlapping active families', function () {
    $user = User::factory()->create();
    $affected = Brand::factory()->for($user)->create();
    $untouched = Brand::factory()->for($user)->create();
    foreach ([[$affected, 'Inter', null], [$untouched, 'Inter', now()], [$untouched, 'Orbitron', null]] as [$brand, $family, $archived]) {
        StudioFont::create(['user_id' => $user->id, 'brand_id' => $brand->id, 'name' => "$family 700", 'family' => $family,
            'weight' => 700, 'style' => 'normal', 'status' => 'ready', 'archived_at' => $archived, 'format' => 'woff2',
            'mime' => 'font/woff2', 'size' => 20, 'sha256' => str_repeat('a', 64), 'source_sha256' => str_repeat('a', 64),
            'disk' => 'local', 'path' => "fixture-$family.woff2"]);
    }
    $before = [$affected->refresh()->studio_font_catalog_version, $untouched->refresh()->studio_font_catalog_version];
    $migration = require database_path('migrations/2026_12_03_180400_invalidate_studio_font_resolution_caches.php');
    $migration->up();
    expect($affected->refresh()->studio_font_catalog_version)->toEqual($before[0] + 1)
        ->and($untouched->refresh()->studio_font_catalog_version)->toEqual($before[1]);
    $migration->down();
    expect($affected->refresh()->studio_font_catalog_version)->toEqual($before[0] + 2)
        ->and($untouched->refresh()->studio_font_catalog_version)->toEqual($before[1]);
});

test('Studio FontLibrary migration rewrites nested designs and revisions, rehashes and rolls back lossily', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $design = app(StudioService::class)->create($user, $brand, ['name' => 'Historical fonts', 'document' => StudioDocument::blank(), 'is_template' => true]);
    $legacy = StudioDocument::blank();
    $legacy['pages'][0]['elements'] = [['type' => 'group', 'elements' => [
        ['type' => 'text', 'text' => 'Georgia', 'fontFamily' => 'Georgia', 'fontWeight' => 700],
        ['type' => 'chart', 'chart' => ['style' => ['fontFamily' => 'Verdana']]],
        ['type' => 'text', 'fontFamily' => 'Times New Roman', 'font_id' => 23],
    ]]];
    $legacy['timeline']['captions']['style']['fontFamily'] = 'Trebuchet MS';
    $rows = [DB::table('studio_designs')->where('id', $design->id), DB::table('studio_design_revisions')->where('design_id', $design->id)];
    $flags = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;
    foreach ($rows as $row) {
        $row->update(['document' => json_encode($legacy, $flags)]);
    }
    $rows[0]->update(['thumbnail_revision' => 1]);
    $export = app(StudioAvLifecycle::class)->initialize($user, DesignExport::create([
        'user_id' => $user->id, 'brand_id' => $brand->id, 'design_id' => $design->id,
        'revision' => 1, 'format' => 'mp4', 'pages' => ['page_1'],
    ]));
    $workspace = DB::table('studio_av_workspaces')->where('export_id', $export->id);
    $workspace->update(['source_metadata' => '{"assets":[],"fonts":[]}']);
    $assertStored = function (array $expected) use ($rows, $export, $workspace, $flags): void {
        foreach ($rows as $row) {
            expect(json_decode($row->value('document'), true, flags: JSON_THROW_ON_ERROR))->toBe($expected);
        }
        $hash = hash('sha256', json_encode($expected, $flags));
        $fingerprint = app(StudioAvStore::class)->fingerprint($export, $hash);
        expect($export->refresh()->render_state)->toMatchArray(['document_hash' => $hash, 'fingerprint' => $fingerprint]);
        expect($workspace->value('fingerprint'))->toBe($fingerprint);
    };

    $file = database_path('migrations/2026_12_03_180200_replace_studio_legacy_font_families.php');
    expect(is_file($file))->toBeTrue('Studio FontLibrary has no migration for saved documents');
    $migration = require $file;
    $migration->up();
    $migration->up();
    $expected = $legacy;
    $expected['pages'][0]['elements'][0]['elements'][0]['fontFamily'] = 'Lora';
    $expected['pages'][0]['elements'][0]['elements'][1]['chart']['style']['fontFamily'] = 'Inter';
    $expected['pages'][0]['elements'][0]['elements'][2]['fontFamily'] = 'Lora';
    $expected['timeline']['captions']['style']['fontFamily'] = 'Inter';
    $assertStored($expected);
    expect($rows[0]->value('thumbnail_revision'))->toBeNull()
        ->and($design->refresh()->revision)->toBe(1)
        ->and($design->revisions()->count())->toBe(1);
    expect($workspace->value('source_metadata'))->toBeNull();

    $migration->down();
    $legacy['pages'][0]['elements'][0]['elements'][2]['fontFamily'] = 'Georgia';
    $legacy['timeline']['captions']['style']['fontFamily'] = 'Verdana';
    $assertStored($legacy);
});
