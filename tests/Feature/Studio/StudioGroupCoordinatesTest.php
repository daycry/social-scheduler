<?php

use App\Models\Brand;
use App\Models\Studio\DesignExport;
use App\Models\User;
use App\Services\Studio\StudioAvLifecycle;
use App\Services\Studio\StudioAvStore;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioService;
use Illuminate\Support\Facades\DB;
use Tests\Support\McpClient;

uses(McpClient::class);

function studioLegacyGroupDocument(): array
{
    return json_decode(file_get_contents(__DIR__.'/../../Fixtures/studio-legacy-group.json'), true, flags: JSON_THROW_ON_ERROR);
}

test('group coordinate migration preserves nested geometry and rehashes the original revision', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $design = app(StudioService::class)->create($user, $brand, ['name' => 'Legacy group', 'document' => StudioDocument::blank()]);
    $legacy = studioLegacyGroupDocument();
    $rows = [DB::table('studio_designs')->where('id', $design->id), DB::table('studio_design_revisions')->where('design_id', $design->id)->where('revision', 1)];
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
    $export->update(['status' => 'processing']);
    $migration = require database_path('migrations/2026_12_03_180300_rebase_studio_group_coordinates.php');
    $migration->up();

    $expected = json_decode(file_get_contents(__DIR__.'/../../Fixtures/studio-rebased-group.json'), true, flags: JSON_THROW_ON_ERROR);
    foreach ($rows as $row) {
        expect(json_decode($row->value('document'), true, flags: JSON_THROW_ON_ERROR))->toBe($expected);
    }
    app(StudioDocument::class)->validate($user, $brand, $expected);
    $hash = hash('sha256', json_encode($expected, $flags));
    $fingerprint = app(StudioAvStore::class)->fingerprint($export, $hash);
    expect($export->refresh()->render_state)->toMatchArray(['document_hash' => $hash, 'fingerprint' => $fingerprint, 'restart_render' => true])
        ->and($export->status)->toBe('failed')
        ->and($workspace->value('fingerprint'))->toBe($fingerprint)
        ->and($workspace->value('source_metadata'))->toBeNull()
        ->and($rows[0]->value('thumbnail_revision'))->toBeNull();

    $migration->down();
    foreach ($rows as $row) {
        expect(json_decode($row->value('document'), true, flags: JSON_THROW_ON_ERROR))->toEqual($legacy);
    }
    $restored = json_decode($rows[1]->value('document'), true, flags: JSON_THROW_ON_ERROR);
    $restoredHash = hash('sha256', json_encode($restored, $flags));
    expect($export->refresh()->render_state['document_hash'])->toBe($restoredHash);
});

test('group coordinate migration records a checkpoint for each changed design and rollback keeps revisions monotonic', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $studio = app(StudioService::class);
    $legacy = studioLegacyGroupDocument();
    $design = $studio->create($user, $brand, ['name' => 'Group template', 'document' => $legacy, 'is_template' => true]);
    $design = $studio->update($user, $design, ['name' => $design->name, 'document' => $legacy, 'revision' => 1, 'autosave' => true]);
    $unchanged = $studio->create($user, $brand, ['name' => 'Blank', 'document' => StudioDocument::blank()]);
    $migration = require database_path('migrations/2026_12_03_180300_rebase_studio_group_coordinates.php');

    $migration->up();
    expect($design->refresh()->revision)->toBe(3)
        ->and($unchanged->refresh()->revision)->toBe(1);
    $history = $design->revisions()->orderBy('revision')->get();
    expect($history->pluck('revision')->all())->toBe([1, 2, 3])
        ->and($history[1]->autosave)->toBeTrue()
        ->and($history[1]->superseded_at)->toBeNull()
        ->and($history[2]->getAttributes())->toMatchArray([
            'user_id' => $user->id, 'author_id' => $user->id, 'name' => $design->name, 'superseded_at' => null,
        ])
        ->and($history[2]->autosave)->toBeFalse()
        ->and($history[2]->document)->toBe($design->document)
        ->and($history[2]->kit_reference)->toBe($design->kit_reference);

    $migration->down();
    expect($design->refresh()->revision)->toBe(4)
        ->and($design->document)->toEqual($legacy)
        ->and($design->revisions()->orderBy('revision')->pluck('revision')->all())->toBe([1, 2, 3, 4]);
    foreach ($design->revisions()->get() as $revision) {
        expect($revision->document)->toEqual($legacy);
    }
});

test('group coordinate migration rejects stale writes via :dataset', function (string $channel) {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $key = $this->mcpKey($user, ['designs:read', 'designs:write']);
    $legacy = studioLegacyGroupDocument();
    $legacy['pages'][0]['elements'][] = ['id' => 'line', 'type' => 'line', 'x' => 0, 'y' => 0, 'width' => 20, 'height' => 10];
    $design = app(StudioService::class)->create($user, $brand, ['name' => 'Group', 'document' => $legacy]);
    $legacy['pages'][0]['elements'][1]['mask'] = ['type' => 'ellipse'];
    $design->update(['document' => $legacy]);
    $design->revisions()->firstOrFail()->update(['document' => $legacy]);
    $url = '/api/v1/designs/'.$design->uuid;
    $headers = ['Authorization' => 'Bearer '.$key];
    if ($channel === 'MCP') {
        [$error, $previous] = $this->callTool($key, 'get_design', ['design_id' => $design->uuid]);
        expect($error)->toBeFalse();
    } else {
        $previous = $this->getJson($url, $headers)->assertOk()->json();
    }

    $migration = require database_path('migrations/2026_12_03_180300_rebase_studio_group_coordinates.php');
    $migration->up();
    $payload = ['name' => 'Stale', 'document' => $previous['document'], 'revision' => $previous['revision']];
    if ($channel === 'MCP') {
        [$error, $message] = $this->callTool($key, 'update_design', ['design_id' => $design->uuid] + $payload);
        expect($error)->toBeTrue()->and($message)->toStartWith('409:');
    } else {
        app('auth')->forgetGuards();
        $this->patchJson($url, $payload, $headers)->assertConflict();
    }
    expect($design->refresh()->name)->toBe('Group')->and($design->revision)->toBe(2);
})->with(['API', 'MCP']);

test('group coordinate migration removes line masks from current and historical documents', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $legacy = StudioDocument::blank();
    $legacy['pages'][0]['elements'][] = ['id' => 'line', 'type' => 'line', 'x' => 0, 'y' => 0, 'width' => 20, 'height' => 10];
    $design = app(StudioService::class)->create($user, $brand, ['name' => 'Line', 'document' => $legacy]);
    $legacy['pages'][0]['elements'][0]['mask'] = ['type' => 'ellipse'];
    $design->update(['document' => $legacy]);
    $design->revisions()->firstOrFail()->update(['document' => $legacy]);
    $migration = require database_path('migrations/2026_12_03_180300_rebase_studio_group_coordinates.php');

    $migration->up();

    expect($design->refresh()->document['pages'][0]['elements'][0])->not->toHaveKey('mask')
        ->and($design->revision)->toBe(2);
    foreach ($design->revisions()->get() as $revision) {
        expect($revision->document)->toBe($design->document);
    }
});
