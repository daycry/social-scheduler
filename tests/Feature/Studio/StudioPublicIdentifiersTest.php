<?php

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\BrandKit;
use App\Models\Studio\DesignExport;
use App\Models\Studio\StudioAiJob;
use App\Models\Studio\StudioDataset;
use App\Models\Studio\StudioFont;
use App\Models\User;
use App\Services\Sites\SiteService;
use App\Services\Studio\StudioAssets;
use App\Services\Studio\StudioAvLifecycle;
use App\Services\Studio\StudioAvStore;
use App\Services\Studio\StudioChartSpec;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

test('Studio documents accept UUID references and reject integers', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $document = ['schema_version' => 1, 'width' => 480, 'height' => 480, 'pages' => [
        ['id' => 'page', 'background' => '#ffffff', 'elements' => [
            ['id' => 'image', 'type' => 'image', 'x' => 0, 'y' => 0, 'width' => 100, 'height' => 100, 'asset_id' => 123],
        ]],
    ]];

    $asset = MediaAsset::factory()->for($user)->create(['status' => MediaAsset::STATUS_READY]);
    $audio = MediaAsset::factory()->for($user)->create(['status' => MediaAsset::STATUS_READY, 'kind' => 'audio', 'duration' => 3, 'audio_codec' => 'aac']);
    $font = StudioFont::create(['user_id' => $user->id, 'brand_id' => $brand->id, 'family' => 'Atlas', 'name' => 'Atlas',
        'style' => 'normal', 'weight' => 400, 'disk' => 'local', 'path' => 'atlas.woff2', 'format' => 'woff2', 'mime' => 'font/woff2',
        'size' => 16, 'status' => 'ready', 'sha256' => str_repeat('a', 64), 'source_sha256' => str_repeat('a', 64)]);
    foreach ([$asset, $audio] as $resource) {
        app(StudioAssets::class)->attach($user, $brand, $resource->id);
    }
    $document['schema_version'] = 2;
    $document['pages'][0]['elements'][0]['asset_id'] = $asset->uuid;
    $document['pages'][0]['elements'][] = ['id' => 'text', 'type' => 'text', 'x' => 0, 'y' => 0, 'width' => 100, 'height' => 100,
        'text' => 'Atlas', 'font_id' => $font->uuid, 'fontFamily' => $font->family];
    $document['timeline'] = ['fps' => 30, 'audio_tracks' => [['id' => 'music', 'asset_id' => $audio->uuid, 'start' => 0, 'duration' => 1]],
        'captions' => ['style' => ['font_id' => $font->uuid], 'cues' => []]];

    $validator = app(StudioDocument::class);
    expect($validator->validate($user, $brand, $document))->toBe($document);
    foreach (['pages.0.elements.0.asset_id', 'pages.0.elements.1.font_id', 'timeline.audio_tracks.0.asset_id', 'timeline.captions.style.font_id'] as $path) {
        $invalid = $document;
        Arr::set($invalid, $path, 123);
        expect(fn () => $validator->validate($user, $brand, $invalid))->toThrow(ValidationException::class, 'UUID');
    }

    $chart = ['binding' => ['dataset' => ['id' => $asset->uuid, 'revision' => 1, 'sha256' => str_repeat('a', 64)],
        'category_column' => 'category', 'series_columns' => ['value']], 'style' => ['font_id' => $font->uuid]];
    expect(StudioChartSpec::normalize($chart)['binding']['dataset']['id'])->toBe($asset->uuid)
        ->and(StudioChartSpec::normalize($chart)['style']['font_id'])->toBe($font->uuid);
    foreach (['binding.dataset.id', 'style.font_id'] as $path) {
        $invalid = $chart;
        Arr::set($invalid, $path, 123);
        expect(fn () => StudioChartSpec::normalize($invalid))->toThrow(ValidationException::class, 'UUID');
    }
});

test('Studio reference migration is reversible and idempotent', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $asset = MediaAsset::factory()->for($user)->create();
    $audio = MediaAsset::factory()->for($user)->create(['kind' => 'audio']);
    $font = StudioFont::create(['user_id' => $user->id, 'brand_id' => $brand->id, 'family' => 'Legacy', 'name' => 'Legacy',
        'style' => 'normal', 'weight' => 400, 'disk' => 'local', 'path' => 'legacy.woff2', 'format' => 'woff2', 'mime' => 'font/woff2',
        'size' => 16, 'sha256' => str_repeat('a', 64), 'source_sha256' => str_repeat('a', 64)]);
    $dataset = StudioDataset::create(['user_id' => $user->id, 'brand_id' => $brand->id, 'name' => 'Legacy table',
        'revision' => 1, 'column_count' => 2, 'row_count' => 1]);
    $design = app(StudioService::class)->create($user, $brand, ['name' => 'Legacy model references', 'is_template' => true, 'document' => StudioDocument::blank()]);
    $job = StudioAiJob::create(['user_id' => $user->id, 'brand_id' => $brand->id, 'kind' => 'generate', 'prompt' => 'Legacy',
        'provider' => 'openai', 'model' => 'fixture', 'fingerprint' => str_repeat('c', 64), 'status' => 'ready', 'output_media_ids' => [$asset->id]]);
    $asset->update(['source' => 'ai', 'source_ref' => json_encode(['provider' => 'openai', 'job' => $job->id], JSON_THROW_ON_ERROR)]);
    $orphan = MediaAsset::factory()->for($user)->create(['source' => 'ai', 'source_ref' => json_encode(['provider' => 'openai', 'job' => $job->id + 1], JSON_THROW_ON_ERROR)]);
    $legacy = $design->document;
    $legacy['pages'][0]['elements'][] = ['type' => 'image', 'asset_id' => $asset->id];
    $legacy['pages'][0]['elements'][] = ['type' => 'text', 'font_id' => $font->id];
    $legacy['pages'][0]['elements'][] = ['type' => 'chart', 'chart' => [
        'binding' => ['dataset' => ['id' => $dataset->id, 'revision' => 1, 'sha256' => str_repeat('b', 64)]],
        'style' => ['font_id' => $font->id],
    ]];
    $legacy['timeline']['audio_tracks'][] = ['id' => 'audio', 'asset_id' => $audio->id];
    $legacy['timeline']['captions']['style'] = ['font_id' => $font->id];
    $legacyJson = json_encode($legacy, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    $legacyKit = ['palette' => [], 'fonts' => [$font->family, 'Arial'], 'font_ids' => [$font->id, null], 'logos' => [$asset->id]];
    $snapshots = ['document' => $legacyJson, 'kit_reference' => json_encode($legacyKit, JSON_THROW_ON_ERROR)];
    DB::table('studio_designs')->where('id', $design->id)->update($snapshots + ['thumbnail_revision' => 1]);
    DB::table('studio_design_revisions')->where('design_id', $design->id)->update($snapshots);
    $kit = BrandKit::create($legacyKit + ['user_id' => $user->id, 'brand_id' => $brand->id, 'watermark' => ['logo_id' => $asset->id]]);
    $export = DesignExport::create(['user_id' => $user->id, 'brand_id' => $brand->id, 'design_id' => $design->id, 'revision' => 1,
        'format' => 'mp4', 'status' => 'pending', 'pages' => ['page_1'], 'media_ids' => [$asset->id],
        'options' => ['watermark' => ['logo_id' => $asset->id]]]);
    $originalHash = hash('sha256', $legacyJson);
    $store = app(StudioAvStore::class);
    $originalFingerprint = $store->fingerprint($export, $originalHash);
    $export = app(StudioAvLifecycle::class)->initialize($user, $export);
    $workspace = $store->workspace($export);
    $workspace->update(['source_metadata' => ['assets' => [['id' => $asset->id]]], 'plan' => ['assetIds' => [$asset->id]]]);
    $site = app(SiteService::class)->create($user, $brand, 'Legacy site', 'legacy-site');
    $siteDraft = ['pages' => [['blocks' => [
        ['type' => 'design', 'export_id' => $export->id, 'media_id' => $asset->id],
        ['type' => 'gallery', 'items' => [['media_id' => $asset->id]]],
    ]]]];
    $site->update(['draft' => $siteDraft, 'published' => $siteDraft + ['media' => [$asset->id]]]);

    $file = database_path('migrations/2026_12_04_120000_use_public_uuids_in_studio_documents.php');
    expect(is_file($file))->toBeTrue();
    $migration = require $file;
    $migration->up();
    $rewritten = $design->fresh();
    $renderState = $export->fresh()->render_state;
    $documentHash = hash('sha256', json_encode($rewritten->document, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    expect($rewritten->document['pages'][0]['elements'][0]['asset_id'])->toBe($asset->uuid)
        ->and($rewritten->document['pages'][0]['elements'][1]['font_id'])->toBe($font->uuid)
        ->and($rewritten->document['pages'][0]['elements'][2]['chart']['binding']['dataset']['id'])->toBe($dataset->uuid)
        ->and($rewritten->document['pages'][0]['elements'][2]['chart']['style']['font_id'])->toBe($font->uuid)
        ->and($rewritten->document['timeline']['audio_tracks'][0]['asset_id'])->toBe($audio->uuid)
        ->and($rewritten->document['timeline']['captions']['style']['font_id'])->toBe($font->uuid)
        ->and($rewritten->thumbnail_revision)->toBeNull()
        ->and(json_decode(DB::table('studio_design_revisions')->where('design_id', $design->id)->value('document'), true))->toBe($rewritten->document)
        ->and($export->fresh()->media_ids)->toBe([$asset->uuid])
        ->and($job->fresh()->output_media_ids)->toBe([$asset->uuid])
        ->and(json_decode($asset->fresh()->source_ref, true)['job'])->toBe($job->uuid)
        ->and(json_decode($orphan->fresh()->source_ref, true))->toBe(['provider' => 'openai'])
        ->and($export->fresh()->options['watermark']['logo_id'])->toBe($asset->uuid)
        ->and($rewritten->kit_reference['font_ids'])->toBe([$font->uuid, null])
        ->and($kit->fresh()->logos)->toBe([$asset->uuid])
        ->and($kit->fresh()->watermark['logo_id'])->toBe($asset->uuid)
        ->and($site->fresh()->draft['pages'][0]['blocks'][0])->toBe(['type' => 'design', 'export_id' => $export->uuid, 'media_id' => $asset->uuid])
        ->and($site->fresh()->draft['pages'][0]['blocks'][1]['items'][0]['media_id'])->toBe($asset->uuid)
        ->and($site->fresh()->published['media'])->toBe([$asset->uuid])
        ->and($export->fresh()->status)->toBe('failed')
        ->and($workspace->fresh()->source_metadata)->toBeNull()
        ->and($workspace->fresh()->plan)->toBeNull()
        ->and($workspace->fresh()->fingerprint)->toBe($renderState['fingerprint'])
        ->and($renderState['document_hash'])->toBe($documentHash)
        ->and($renderState['fingerprint'])->toBe($store->fingerprint($export->fresh(), $documentHash));
    $migration->up();
    expect($design->fresh()->document)->toBe($rewritten->document)
        ->and($export->fresh()->render_state)->toBe($renderState);
    $migration->down();
    expect($design->fresh()->document)->toBe($legacy)
        ->and($export->fresh()->media_ids)->toBe([$asset->id])
        ->and($job->fresh()->output_media_ids)->toBe([$asset->id])
        ->and(json_decode($asset->fresh()->source_ref, true)['job'])->toBe($job->id)
        ->and($export->fresh()->options['watermark']['logo_id'])->toBe($asset->id)
        ->and($design->fresh()->kit_reference)->toBe($legacyKit)
        ->and($site->fresh()->published)->toBe($siteDraft + ['media' => [$asset->id]])
        ->and($export->fresh()->render_state['fingerprint'])->toBe($originalFingerprint);
});

test('migration retires cached AV metadata for documents using an implicit font', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $design = app(StudioService::class)->create($user, $brand, ['name' => 'Legacy implicit font', 'document' => StudioDocument::blank()]);
    $export = DesignExport::create(['user_id' => $user->id, 'brand_id' => $brand->id, 'design_id' => $design->id, 'revision' => 1,
        'format' => 'mp4', 'status' => 'pending', 'pages' => ['page_1'], 'options' => []]);
    $export = app(StudioAvLifecycle::class)->initialize($user, $export);
    $workspace = app(StudioAvStore::class)->workspace($export);
    $workspace->update(['source_metadata' => ['assets' => [], 'fonts' => [['id' => 123]]], 'plan' => ['fontIds' => [123]]]);
    $migration = require database_path('migrations/2026_12_04_120000_use_public_uuids_in_studio_documents.php');

    $migration->up();

    expect($export->fresh()->status)->toBe('failed')
        ->and($workspace->fresh()->source_metadata)->toBeNull()
        ->and($workspace->fresh()->plan)->toBeNull();
});

test('the studio migration drops orphan output references and counts each missing id', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $asset = MediaAsset::factory()->for($user)->create();
    $missing = $asset->id + 1;
    $kit = BrandKit::create(['user_id' => $user->id, 'brand_id' => $brand->id, 'palette' => [], 'fonts' => [], 'logos' => [$asset->id, $missing]]);
    $site = app(SiteService::class)->create($user, $brand, 'Legacy site', 'missing-reference');
    $site->update(['published' => ['media' => [$missing, $asset->id]]]);
    $design = app(StudioService::class)->create($user, $brand, ['name' => 'Legacy missing font', 'document' => StudioDocument::blank()]);
    $document = $design->document;
    $document['pages'][0]['elements'][] = ['type' => 'text', 'font_id' => 901, 'fontFamily' => 'Arial', 'text' => 'Keep me'];
    $design->forceFill(['document' => $document])->save();
    $warnings = [];
    Log::shouldReceive('warning')->andReturnUsing(function (string $message, array $context) use (&$warnings): void {
        $warnings[$message][] = $context;
    });
    $migration = require database_path('migrations/2026_12_04_120000_use_public_uuids_in_studio_documents.php');

    $migration->up();
    $migration->up();

    expect($kit->fresh()->logos)->toBe([$asset->uuid])
        ->and($site->fresh()->published)->toBe(['media' => [$asset->uuid]])
        ->and($design->fresh()->document['pages'][0]['elements'][0])->toBe(['type' => 'text', 'fontFamily' => 'Arial', 'text' => 'Keep me']);
    expect($warnings['studio.public_uuid.orphan_reference'])->toBe([
        // The kit, both design snapshots, and the published site carry the same orphan.
        ['table' => 'media_assets', 'id' => $missing, 'count' => 4],
        ['table' => 'studio_fonts', 'id' => 901, 'count' => 1],
    ]);
});

test('the studio migration rolls back earlier writes if an element has lost its required asset', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $asset = MediaAsset::factory()->for($user)->create();
    $kit = BrandKit::create(['user_id' => $user->id, 'brand_id' => $brand->id, 'palette' => [], 'fonts' => [], 'logos' => [$asset->id]]);
    $design = app(StudioService::class)->create($user, $brand, ['name' => 'Legacy missing image', 'document' => StudioDocument::blank()]);
    $document = $design->document;
    $document['pages'][0]['elements'][] = ['type' => 'image', 'asset_id' => $asset->id + 1];
    $design->forceFill(['document' => $document])->save();
    $migration = require database_path('migrations/2026_12_04_120000_use_public_uuids_in_studio_documents.php');

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'media_assets.id:')
        ->and($kit->fresh()->logos)->toBe([$asset->id])
        ->and($design->fresh()->document['pages'][0]['elements'][0]['asset_id'])->toBe($asset->id + 1);
});

test('a published site still renders when a legacy block has lost its image', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $sites = app(SiteService::class);
    $site = $sites->publish($user, $sites->create($user, $brand, 'Public title', 'missing-site-image'));
    $published = $site->published;
    $published['pages'][0]['blocks'][] = ['type' => 'image', 'media_id' => 999, 'alt' => 'Missing image', 'caption' => ''];
    $published['media'][] = 999;
    $site->forceFill(['published' => $published])->save();
    $migration = require database_path('migrations/2026_12_04_120000_use_public_uuids_in_studio_documents.php');

    $migration->up();

    $this->get(route('sites.public', $site->slug))->assertOk()->assertSee('Public title')->assertDontSee('Missing image');
});

test('system templates contain no stored model references', function () {
    $contents = file_get_contents(resource_path('js/Studio/templates.generated.json'));

    expect($contents)->not->toMatch('/"(?:asset_id|font_id|dataset|font_ids|logos|logo_id|media_ids|media_id|export_id)"\s*:/');
});
