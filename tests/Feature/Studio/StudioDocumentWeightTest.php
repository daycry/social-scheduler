<?php

use App\Models\Brand;
use App\Models\Studio\DesignExport;
use App\Models\User;
use App\Services\Studio\StudioAvLifecycle;
use App\Services\Studio\StudioAvStore;
use App\Services\Studio\StudioCaptionData;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

test('studio document accepts only numeric weights in hundreds', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $document = StudioDocument::blank();
    $validator = app(StudioDocument::class);

    foreach ([100, 200, 300, 400, 500, 600, 700, 800, 900, 400.0] as $weight) {
        $document['pages'][0]['elements'] = [[
            'id' => 'text', 'type' => 'text', 'text' => 'Weight', 'fontWeight' => $weight,
            'x' => 0, 'y' => 0, 'width' => 200, 'height' => 40,
        ]];
        $validator->validate($user, $brand, $document);
    }

    foreach ([0, 99, 150, 901, 1000, 400.5, '400', 'normal', 'bold', true, null] as $weight) {
        $document['pages'][0]['elements'][0]['fontWeight'] = $weight;
        try {
            $validator->validate($user, $brand, $document);
            test()->fail('Accepted weight '.var_export($weight, true));
        } catch (ValidationException $exception) {
            expect($exception->errors()['document.pages.0.elements.0.fontWeight'][0])->toContain('100', '900');
        }
    }
});

test('studio caption style uses the same integer weights', function () {
    $captions = app(StudioCaptionData::class);
    expect($captions->style(['fontWeight' => 800]))->toBe(['fontWeight' => 800]);
    expect(fn () => $captions->style(['fontWeight' => 'bold']))->toThrow(ValidationException::class, 'fontWeight');
});

test('studio data migration round trips legacy weights and rehashes exports in both directions', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $design = app(StudioService::class)->create($user, $brand, ['name' => 'Historical weight', 'document' => StudioDocument::blank(), 'is_template' => true]);
    $legacy = StudioDocument::blank();
    $legacy['pages'][0]['elements'] = [['type' => 'group', 'elements' => [
        ['type' => 'text', 'text' => 'bold', 'fontWeight' => 'normal'],
        ['type' => 'chart', 'chart' => ['style' => ['fontWeight' => 'bold']]],
        ['type' => 'text', 'fontWeight' => 800],
    ]]];
    $legacy['timeline']['captions']['style']['fontWeight'] = 'bold';
    $rows = [DB::table('studio_designs')->where('id', $design->id), DB::table('studio_design_revisions')->where('design_id', $design->id)];
    foreach ($rows as $row) {
        $row->update(['document' => json_encode($legacy, JSON_THROW_ON_ERROR)]);
    }
    $rows[0]->update(['thumbnail_revision' => 1]);
    $export = DesignExport::create([
        'user_id' => $user->id, 'brand_id' => $brand->id, 'design_id' => $design->id,
        'revision' => 1, 'format' => 'mp4', 'pages' => ['page_1'],
    ]);
    $export = app(StudioAvLifecycle::class)->initialize($user, $export);
    expect($export->refresh()->render_state)->toHaveKey('document_hash');
    $migration = require database_path('migrations/2026_12_03_180000_normalize_studio_font_weights.php');
    $expected = $legacy;
    $expected['pages'][0]['elements'][0]['elements'][0]['fontWeight'] = 400;
    $expected['pages'][0]['elements'][0]['elements'][1]['chart']['style']['fontWeight'] = 700;
    $expected['timeline']['captions']['style']['fontWeight'] = 700;
    $assertStored = function (array $expected) use ($rows, $export): void {
        foreach ($rows as $row) {
            expect(json_decode($row->value('document'), true, flags: JSON_THROW_ON_ERROR))->toBe($expected);
        }
        $hash = hash('sha256', json_encode($expected, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $fingerprint = app(StudioAvStore::class)->fingerprint($export, $hash);
        expect($export->refresh()->render_state)->toMatchArray(['document_hash' => $hash, 'fingerprint' => $fingerprint]);
        expect(DB::table('studio_av_workspaces')->where('export_id', $export->id)->value('fingerprint'))->toBe($fingerprint);
    };

    $migration->up();
    $migration->up();
    $assertStored($expected);
    expect($rows[0]->value('thumbnail_revision'))->toBeNull();
    $legacy['pages'][0]['elements'][0]['elements'][2]['fontWeight'] = 'bold';
    $migration->down();
    $assertStored($legacy);
    $expected['pages'][0]['elements'][0]['elements'][2]['fontWeight'] = 700;
    $migration->up();
    $assertStored($expected);
});

test('studio weight migration reports the table and ID of invalid JSON', function (string $table) {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $design = app(StudioService::class)->create($user, $brand, ['name' => 'Invalid historical weight', 'document' => StudioDocument::blank()]);
    $row = DB::table($table)->where($table === 'studio_designs' ? 'id' : 'design_id', $design->id);
    $id = $row->value('id');
    $row->update(['document' => '{"fontWeight":']);

    $migration = require database_path('migrations/2026_12_03_180000_normalize_studio_font_weights.php');
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, "$table id=$id");
})->with(['studio_designs', 'studio_design_revisions']);

test('studio weight migration restarts cached audiovisual work from a fresh plan on retry', function (string $format, string $status) {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $design = app(StudioService::class)->create($user, $brand, ['name' => 'Queued render', 'document' => StudioDocument::blank()]);
    $lifecycle = app(StudioAvLifecycle::class);
    $export = $lifecycle->initialize($user, DesignExport::create([
        'user_id' => $user->id, 'brand_id' => $brand->id, 'design_id' => $design->id,
        'revision' => 1, 'format' => $format, 'pages' => ['page_1'],
    ]));
    $workspace = DB::table('studio_av_workspaces')->where('export_id', $export->id);
    $workspace->update(['source_metadata' => '{"assets":[],"fonts":[]}']);
    $state = $export->render_state;
    DB::table('studio_av_steps')->insert([
        'workspace_id' => $workspace->value('id'), 'generation' => $state['generation'], 'position' => 1, 'phase' => 'render', 'item' => 0,
    ]);
    $export->update(['status' => $status, 'render_state' => array_replace($state, ['position' => 1, 'total' => 2])]);

    $migration = require database_path('migrations/2026_12_03_180000_normalize_studio_font_weights.php');
    $migration->up();
    expect($export->refresh()->status)->toBe('failed')
        ->and($export->error)->toBe('Se actualizó el motor tipográfico; reintenta la exportación')
        ->and($workspace->value('source_metadata'))->toBeNull();

    $retried = $lifecycle->retry($user, $export);
    expect($retried->status)->toBe('pending')
        ->and($retried->render_state['position'])->toBe(0)
        ->and($retried->render_state['generation'])->not->toBe($state['generation'])
        ->and($retried->render_state['reuse_generation'])->toBeNull();
})->with([['mp4', 'processing'], ['gif', 'pending']]);
