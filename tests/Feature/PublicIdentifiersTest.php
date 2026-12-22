<?php

use App\Models\Brand;
use App\Models\CalendarView;
use App\Models\Campaign;
use App\Models\Canva\CanvaJob;
use App\Models\InboxComment;
use App\Models\InboxCommentNote;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\PostTarget;
use App\Models\Report;
use App\Models\SavedText;
use App\Models\SocialAccount;
use App\Models\Studio\Design;
use App\Models\Studio\DesignExport;
use App\Models\Studio\StudioAiJob;
use App\Models\Studio\StudioBulkRun;
use App\Models\Studio\StudioDataset;
use App\Models\Studio\StudioDatasetRevision;
use App\Models\Studio\StudioFont;
use App\Models\Studio\StudioImageJob;
use App\Models\User;
use App\Notifications\ConnectionExpiring;
use App\Notifications\PostWorkflowActivity;
use App\Services\Sites\SiteService;
use App\Services\SmartLinkService;
use App\Services\Studio\StudioAssets;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\FakeGraph;
use Tests\Support\McpClient;

uses(McpClient::class);

require_once __DIR__.'/Canva/CanvaTestSupport.php';
require_once __DIR__.'/Mcp/OAuth/Helpers.php';

test('MCP rejects integer model arguments with a UUID validation error', function () {
    [$error, $message] = $this->callTool($this->mcpKey($this->user), 'get_post', ['post_id' => 42]);
    expect($error)->toBeTrue()->and(strtolower($message))->toContain('post_id', 'uuid');
});

test('MCP ownership validation names the schema argument', function () {
    [$error, $message] = $this->callTool($this->mcpKey($this->user), 'generate_report', ['brand_id' => $this->brand->uuid, 'template_id' => 42]);
    expect($error)->toBeTrue()->and($message)->toContain('template_id', 'UUID')->not->toContain('report_template_id');
});

test('inbox assignment responds equally for unrelated and missing users on web and MCP', function () {
    $account = SocialAccount::factory()->for($this->user)->for($this->brand)->create();
    $comment = InboxComment::factory()->create(['brand_id' => $this->brand->id, 'user_id' => $this->user->id, 'social_account_id' => $account->id]);
    $foreign = User::factory()->create();
    $uuids = [$foreign->uuid, (string) Str::uuid7()];
    $webErrors = [];
    foreach ($uuids as $uuid) {
        $this->actingAs($this->user)->from(route('inbox.index'))
            ->post(route('inbox.assign', $comment), ['assigned_user_id' => $uuid])
            ->assertRedirect(route('inbox.index'))->assertSessionHasErrors('assigned_user_id');
        $webErrors[] = session('errors')->first('assigned_user_id');
    }
    expect($webErrors[0])->toBe($webErrors[1]);

    app('auth')->forgetGuards();
    $key = $this->mcpKey($this->user);
    $mcpErrors = [];
    foreach ($uuids as $uuid) {
        [$error, $message] = $this->callTool($key, 'triage_comments', ['action' => 'assign', 'comment_id' => $comment->uuid, 'assigned_user_id' => $uuid]);
        expect($error)->toBeTrue();
        $mcpErrors[] = $message;
    }
    expect($mcpErrors[0])->toBe($mcpErrors[1]);
});

test('MCP read results contain public identifiers', function () {
    [$error, $payload] = $this->callTool($this->mcpKey($this->user), 'list_brands');
    expect($error)->toBeFalse();
    assertPublicIdentifiers($payload, 'list_brands');
    expect($payload['brands'][0]['id'])->toBe($this->brand->uuid);
});

test('public identifiers cover the MCP read catalogue and every API v1 GET route', function () {
    config(['services.mcp.per_minute' => 120, 'queue.studio_connection' => 'sync']);
    canvaEnvironment();
    canvaConnect($this->user, $this->brand, CANVA_BT_SCOPES, ['brand_template', 'autofill']);
    canvaBrandTemplateFakes();
    Http::fake(['api.canva.com/rest/v1/designs*' => Http::response(['items' => [['id' => 'DAF123abcde', 'title' => 'Design']]])]);
    (new FakeGraph)
        ->on('GET', '#^ig_audio$#', ['audio' => [['audio_id' => '11', 'title' => 'Track']]])
        ->on('GET', '#^11$#', ['audio_id' => '11', 'title' => 'Track']);

    $scope = ['user_id' => $this->user->id, 'brand_id' => $this->brand->id];
    $brandArg = ['brand_id' => $this->brand->uuid];
    $account = SocialAccount::factory()->create($scope + ['network' => 'instagram']);
    $post = Post::factory()->create($scope + ['approval_status' => Post::APPROVAL_PENDING]);
    PostTarget::factory()->for($post)->create(['social_account_id' => $account->id, 'user_id' => $this->user->id, 'manual' => true]);
    $trash = Post::factory()->create($scope);
    $trash->delete();
    $view = CalendarView::factory()->for($this->user)->create();
    Campaign::factory()->create($scope);
    $report = Report::factory()->create($scope);
    $comment = InboxComment::factory()->create($scope + ['social_account_id' => $account->id]);
    InboxCommentNote::factory()->create(['user_id' => $this->user->id, 'inbox_comment_id' => $comment->id]);
    $series = PostSeries::create($scope + [
        'frequency' => 'diaria', 'starts_on' => now()->toDateString(), 'time_local' => '12:00',
        'max_occurrences' => 1, 'payload' => ['text' => 'Series'],
    ]);
    $site = app(SiteService::class)->create($this->user, $this->brand, 'UUID Site', 'uuid-site');
    app(SmartLinkService::class)->save($this->user, $this->brand, ['slug' => 'uuid-links', 'title' => 'UUID Links',
        'blocks' => [['type' => 'link', 'label' => 'Example', 'url' => 'https://example.test']]]);

    $asset = MediaAsset::factory()->for($this->user)->create(['disk' => 'local', 'status' => MediaAsset::STATUS_READY]);
    Storage::disk('local')->put($asset->path, canvaPng());
    $audio = MediaAsset::factory()->for($this->user)->create([
        'disk' => 'local', 'kind' => 'audio', 'mime' => 'audio/mpeg', 'audio_codec' => 'mp3', 'duration' => 1, 'status' => MediaAsset::STATUS_READY,
    ]);
    $assets = app(StudioAssets::class);
    $assets->attach($this->user, $this->brand, $asset->id);
    $assets->attach($this->user, $this->brand, $audio->id);
    $fontBytes = 'wOF2fixture';
    $font = StudioFont::create($scope + ['family' => 'Sample', 'name' => 'Sample', 'style' => 'normal', 'weight' => 400,
        'disk' => 'local', 'path' => 'studio-fonts/'.$this->user->id.'/'.$this->brand->id.'/sample.woff2',
        'format' => 'woff2', 'mime' => 'font/woff2', 'size' => strlen($fontBytes), 'sha256' => hash('sha256', $fontBytes),
        'source_sha256' => hash('sha256', $fontBytes), 'status' => 'ready']);
    Storage::disk('local')->put($font->path, $fontBytes);
    $studio = app(StudioService::class);
    $folder = $studio->createFolder($this->user, $this->brand, 'UUID Folder');
    $studio->updateKit($this->user, $this->brand, ['fonts' => ['Sample'], 'font_ids' => [$font->uuid], 'logos' => [$asset->uuid]]);
    $document = StudioDocument::blank();
    $document['schema_version'] = 2;
    $document['timeline'] = ['fps' => 30, 'audio_tracks' => [], 'captions' => [
        'style' => [], 'cues' => [['id' => 'cue', 'start' => 0.5, 'end' => 1.5, 'text' => 'UUID']],
    ]];
    $document['pages'][0]['elements'] = [
        ['id' => 'image', 'type' => 'image', 'x' => 0, 'y' => 0, 'width' => 20, 'height' => 20, 'asset_id' => $asset->uuid],
        ['id' => 'text', 'type' => 'text', 'x' => 0, 'y' => 20, 'width' => 20, 'height' => 20, 'text' => 'UUID', 'fontFamily' => $font->family, 'font_id' => $font->uuid],
    ];
    $design = $studio->create($this->user, $this->brand, ['name' => 'UUID Design', 'document' => $document, 'folder_id' => $folder->id]);
    $export = DesignExport::create($scope + ['design_id' => $design->id, 'revision' => 1, 'format' => 'png', 'pages' => ['page_1'], 'media_ids' => [$asset->uuid], 'status' => 'ready']);
    $table = json_encode([
        'columns' => [['id' => 'label', 'label' => 'Label']], 'rows' => [['id' => 'row', 'values' => ['First']]],
    ], JSON_THROW_ON_ERROR);
    $dataset = StudioDataset::create($scope + ['name' => 'Dataset', 'revision' => 1, 'column_count' => 1, 'row_count' => 1]);
    $datasetPath = "studio-datasets/{$this->user->id}/{$this->brand->id}/".Str::uuid().'.json';
    Storage::disk('local')->put($datasetPath, $table);
    StudioDatasetRevision::create($scope + ['dataset_id' => $dataset->id, 'revision' => 1, 'name' => 'Dataset',
        'column_count' => 1, 'row_count' => 1, 'path' => $datasetPath, 'sha256' => hash('sha256', $table), 'json_bytes' => strlen($table)]);
    $canva = CanvaJob::create($scope + ['kind' => 'export', 'format' => 'png', 'status' => 'ready', 'output_media_ids' => [$asset->uuid]]);
    $ai = StudioAiJob::create($scope + ['kind' => 'generate', 'prompt' => 'Sample', 'provider' => 'openai', 'model' => 'fixture', 'fingerprint' => str_repeat('a', 64), 'status' => 'ready', 'output_media_ids' => [$asset->uuid]]);
    $image = StudioImageJob::create($scope + ['operation' => 'remove_background', 'source_media_id' => $asset->id,
        'output_media_id' => $asset->id, 'model' => 'fixture', 'model_path' => 'fixture', 'model_sha256' => str_repeat('a', 64), 'input_sha256' => str_repeat('a', 64), 'status' => 'ready']);
    $poster = $studio->create($this->user, $this->brand, ['name' => 'UUID Poster', 'document' => StudioDocument::blank()]);
    $bulk = bulkRunFixture($scope, $poster);
    Process::fake(function ($process) use ($asset, $font) {
        $input = json_decode($process->input, true, flags: JSON_THROW_ON_ERROR);
        expect(array_column($input['assets'], 'id'))->toBe([$asset->uuid])
            ->and(array_column($input['fonts'], 'id'))->toBe([$font->uuid]);
        $size = (int) round($input['document']['width'] * $input['scale']);
        imagejpeg(imagecreatetruecolor($size, $size), $process->command[2].DIRECTORY_SEPARATOR.'page-001.jpg');

        return Process::result(output: '{"files":[{"name":"page-001.jpg","mime":"image/jpeg"}]}');
    });

    $key = $this->mcpKey($this->user);
    $tools = [];
    $cursor = null;
    do {
        $page = $this->rpc($key, 'tools/list', $cursor === null ? [] : ['cursor' => $cursor])->assertOk()->json('result');
        array_push($tools, ...$page['tools']);
        $cursor = $page['nextCursor'] ?? null;
    } while ($cursor !== null);
    expect(array_unique(array_column($tools, 'name')))->toHaveCount(69);
    foreach ($tools as $tool) {
        assertModelUuidSchema($tool['inputSchema'], $tool['name']);
    }

    $calls = [
        'compare_competitors' => [$brandArg],
        'get_ads' => [$brandArg],
        'get_best_times' => [$brandArg + ['network' => 'instagram']],
        'get_calendar' => [['view' => $view->uuid]],
        'get_composer_presets' => [$brandArg],
        'get_design' => [['design_id' => $design->uuid]],
        'get_instagram_audio' => [['account_id' => $account->uuid, 'audio_id' => '11']],
        'get_post' => [['post_id' => $post->uuid]],
        'get_post_stats' => [['post_id' => $post->uuid]],
        'get_report' => [['report_id' => $report->uuid]],
        'get_stats' => [$brandArg],
        'list_accounts' => [$brandArg],
        'list_brands' => [[]],
        'list_calendar_views' => [[]],
        'list_campaigns' => [$brandArg],
        'list_comments' => [$brandArg],
        'list_designs' => [$brandArg + ['folder_id' => $folder->uuid]],
        'list_media' => [[]],
        'download_media' => [['media_id' => $asset->uuid]],
        'manage_resources' => [$brandArg + ['action' => 'list_folders']],
        'list_pending_approvals' => [[]],
        'preview_design' => [['design_id' => $design->uuid]],
        'search_instagram_audio' => [['account_id' => $account->uuid]],
        'suggest_hashtags' => [$brandArg],
        'manage_autolist' => [['action' => 'list']],
        'manage_brand_collaborators' => [$brandArg + ['action' => 'list']],
        'manage_brand_kit' => [$brandArg + ['action' => 'get']],
        'manage_canva' => [
            $brandArg + ['action' => 'status'], $brandArg + ['action' => 'designs'],
            $brandArg + ['action' => 'templates'], $brandArg + ['action' => 'templates', 'template_id' => 'BT123abcdef'],
            $brandArg + ['action' => 'get', 'job_id' => $canva->uuid],
        ],
        'manage_design_captions' => [['action' => 'get', 'design_id' => $design->uuid], ['action' => 'export', 'design_id' => $design->uuid, 'format' => 'srt']],
        'manage_design_collaboration' => array_map(fn ($action) => ['action' => $action, 'design_id' => $design->uuid], ['list_shares', 'list_links', 'list_comments', 'list_versions']),
        'manage_design_export' => [['action' => 'get', 'export_id' => $export->uuid]],
        'manage_design_folder' => [$brandArg + ['action' => 'list']],
        'batch_designs' => [['action' => 'slots', 'design_id' => $poster->uuid], $brandArg + ['action' => 'list'], ['action' => 'get', 'run_id' => $bulk->uuid]],
        'manage_post_series' => [['action' => 'list'], ['action' => 'get', 'series_id' => $series->uuid]],
        'manage_saved_texts' => [['action' => 'list']],
        'manage_site' => [$brandArg + ['action' => 'list'], ['action' => 'get_url', 'site_id' => $site->uuid]],
        'manage_smartlink' => [$brandArg + ['action' => 'get'], $brandArg + ['action' => 'stats']],
        'manage_studio_audio' => [$brandArg + ['action' => 'list'], $brandArg + ['action' => 'get', 'media_id' => $audio->uuid]],
        'manage_studio_dataset' => array_map(fn ($action) => $brandArg + ['action' => $action] + match ($action) {
            'list' => [],
            'rows' => ['dataset_id' => $dataset->uuid, 'revision' => 1],
            'export' => ['dataset_id' => $dataset->uuid, 'revision' => 1, 'format' => 'csv'],
            default => ['dataset_id' => $dataset->uuid],
        }, ['list', 'get', 'rows', 'history', 'export']),
        'manage_studio_font' => [$brandArg + ['action' => 'list'], $brandArg + ['action' => 'get', 'font_id' => $font->uuid]],
        'manage_trash' => [['action' => 'list']],
        'process_studio_image' => [$brandArg + ['action' => 'get', 'job_id' => $image->uuid]],
        'generate_studio_image' => [$brandArg + ['action' => 'status'], $brandArg + ['action' => 'get', 'job_id' => $ai->uuid]],
        'create_post' => [$brandArg + ['text' => 'UUID draft', 'schedule' => false]],
        'attach_design_asset' => [$brandArg + ['media_id' => $asset->uuid]],
    ];
    $readNames = array_column(array_filter($tools, fn ($tool) => $tool['annotations']['readOnlyHint'] ?? false), 'name');
    expect(array_diff($readNames, array_keys($calls)))->toBe([]);
    foreach ($calls as $name => $arguments) {
        foreach ($arguments as $args) {
            [$error, $data, $response] = $this->callTool($key, $name, $args);
            $label = $name.(isset($args['action']) ? '.'.$args['action'] : '');
            expect($error)->toBeFalse($label.' '.json_encode($data));
            if ($name === 'preview_design') {
                $response->assertJsonPath('result.content.0.type', 'image');
            } else {
                expect($data)->toBeArray($label);
                assertPublicIdentifiers($data, $label);
            }
        }
    }

    $modelParams = ['brand' => $this->brand->uuid, 'post' => $post->uuid, 'site' => $site->uuid, 'series' => $series->uuid,
        'report' => $report->uuid, 'asset' => $asset->uuid, 'media' => $asset->uuid, 'font' => $font->uuid,
        'design' => $design->uuid, 'export' => $export->uuid, 'dataset' => $dataset->uuid, 'template' => 'BT123abcdef', 'run' => $bulk->uuid];
    $overrides = [
        'api.studio.audio.show' => ['media' => $audio->uuid],
        'api.studio.ai-jobs.show' => ['job' => $ai->uuid],
        'api.studio.image-jobs.show' => ['job' => $image->uuid],
        'api.canva.jobs.show' => ['job' => $canva->uuid],
    ];
    $query = [
        'api.best-times' => ['network' => 'instagram'],
        'api.analytics' => ['from' => now()->subDays(7)->toDateString(), 'to' => now()->subDay()->toDateString()],
        'api.studio.datasets.rows' => ['revision' => 1], 'api.studio.datasets.export' => ['revision' => 1, 'format' => 'csv'],
        'api.studio.captions.export' => ['format' => 'srt'],
    ];
    $streams = ['api.studio.datasets.export', 'api.studio.captions.export', 'api.studio.assets.file', 'api.studio.fonts.file', 'api.studio.shared.asset', 'api.studio.shared.font'];
    // Las descargas firmadas no usan token y se prueban en MediaTransfersTest.
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/') && in_array('GET', $route->methods(), true) && ! in_array('signed', $route->gatherMiddleware(), true));
    app('auth')->forgetGuards();
    foreach ($routes as $route) {
        $name = $route->getName();
        $params = ($overrides[$name] ?? []) + $modelParams;
        $path = route($name, array_intersect_key($params, array_flip($route->parameterNames())) + ($query[$name] ?? []), false);
        $reply = $this->withToken($key)->getJson($path);
        expect($reply->getStatusCode())->toBe(200, $name.' '.$reply->getContent());
        if (in_array($name, $streams, true)) {
            $content = $reply->baseResponse instanceof StreamedResponse ? $reply->streamedContent() : $reply->getContent();
            expect($content)->not->toBeEmpty($name);
        } else {
            assertPublicIdentifiers($reply->json(), $name);
        }
    }
});

function bulkRunFixture(array $scope, Design $design): StudioBulkRun
{
    $run = StudioBulkRun::create($scope + ['design_id' => $design->id, 'design_revision' => 1, 'name' => 'UUID Run', 'request_key' => 'uuid-run', 'request_hash' => str_repeat('a', 64), 'status' => 'completed',
        'document' => $design->document, 'columns' => ['Label'], 'mapping' => ['slots' => [], 'name_column' => 'Label']]);
    $run->items()->create(['position' => 1, 'values' => ['First'], 'status' => 'ready', 'design_id' => $design->id]);

    return $run;
}

function assertModelUuidSchema(array $schema, string $tool, string $path = ''): void
{
    $foreign = ['audio_id', 'element_id', 'page_id'];
    if ($tool === 'manage_canva') {
        array_push($foreign, 'design_id', 'template_id');
    }
    if ($tool === 'batch_designs') {
        $foreign[] = 'pinterest_board_id';
    }
    foreach ($schema['properties'] ?? [] as $field => $property) {
        $key = $path.$field;
        if (! in_array($field, $foreign, true) && (str_ends_with($field, '_id') || str_ends_with($field, '_ids') || ($field === 'id' && $property['type'] === 'integer'))) {
            $type = str_ends_with($field, '_ids') ? $property['items'] : $property;
            expect($type['format'] ?? null)->toBe('uuid', "{$tool}.{$key}");
        }
        assertModelUuidSchema($property['items'] ?? $property, $tool, $key.'.');
    }
}

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
});

test('public identifiers reject integer routes in web and API', function () {
    $post = Post::factory()->for($this->user)->for($this->brand)->create();
    $this->withToken($this->mcpKey($this->user))->getJson('/api/v1/brands/'.$this->brand->id)->assertNotFound();
    $this->getJson('/api/v1/posts/'.$post->id)->assertNotFound();
    app('auth')->forgetGuards();
    $this->actingAs($this->user)->get('/brands/'.$this->brand->id.'/posts/create')->assertNotFound();
    $this->get('/posts/'.$post->id.'/edit')->assertNotFound();
});

test('public identifier inputs reject integer brand filters', function () {
    $this->actingAs($this->user)->getJson('/dashboard?brand_id='.$this->brand->id)
        ->assertUnprocessable()->assertJsonValidationErrors('brand_id');
    $this->get('/dashboard?brand_id='.$this->brand->id)->assertUnprocessable();
});

test('public identifiers reject integer account references in an API post', function () {
    $account = SocialAccount::factory()->for($this->user)->for($this->brand)->create();
    $this->withToken($this->mcpKey($this->user))->postJson('/api/v1/brands/'.$this->brand->uuid.'/posts', [
        'text' => 'Draft', 'schedule' => false,
        'targets' => [['account_id' => $account->id, 'content_type' => 'facebook_text']],
    ])->assertUnprocessable()->assertJsonValidationErrors('targets.0.account_id');
});

test('an Inertia form receives session errors when it submits an integer account reference', function () {
    $account = SocialAccount::factory()->for($this->user)->for($this->brand)->create();
    $composer = route('brands.posts.create', $this->brand);

    $this->actingAs($this->user)->from($composer)->post(route('brands.posts.store', $this->brand), [
        'text' => 'Draft',
        'schedule' => false,
        'targets' => [['account_id' => $account->id, 'content_type' => 'facebook_text']],
    ], ['X-Inertia' => 'true'])->assertRedirect($composer)->assertSessionHasErrors('targets.0.account_id');

    expect(Post::query()->count())->toBe(0);
});

test('public identifiers are used in API props', function () {
    $post = Post::factory()->for($this->user)->for($this->brand)->create();
    SocialAccount::factory()->for($this->user)->for($this->brand)->create();
    $response = $this->withToken($this->mcpKey($this->user))->getJson('/api/v1/brands')->assertOk();
    assertPublicIdentifiers($response->json());
    $response->assertJsonPath('brands.0.id', $this->brand->uuid);
    $response = $this->getJson('/api/v1/posts/'.$post->uuid)->assertOk();
    assertPublicIdentifiers($response->json());
    $response->assertJsonPath('id', $post->uuid)->assertJsonPath('brand_id', $this->brand->uuid);
    assertPublicIdentifiers($this->getJson('/api/v1/brands/'.$this->brand->uuid.'/accounts')->assertOk()->json());

});

test('public identifiers cover the props of authenticated Inertia GET routes', function () {
    config(['health.admin_emails' => [$this->user->email], 'health.native' => false, 'backup.health' => false]);
    $scope = ['user_id' => $this->user->id, 'brand_id' => $this->brand->id];
    $account = SocialAccount::factory()->create($scope + ['network' => 'instagram']);
    $campaign = Campaign::factory()->create($scope);
    (new FakeGraph)->on('GET', '#/media$#', ['data' => []]);
    $post = Post::factory()->create($scope + ['campaign_id' => $campaign->id, 'approval_status' => Post::APPROVAL_PENDING]);
    $target = PostTarget::factory()->for($post)->create(['social_account_id' => $account->id, 'user_id' => $this->user->id, 'manual' => true]);
    $comment = InboxComment::factory()->create($scope + ['social_account_id' => $account->id, 'post_target_id' => $target->id]);
    InboxCommentNote::factory()->create(['user_id' => $this->user->id, 'inbox_comment_id' => $comment->id]);
    CalendarView::factory()->for($this->user)->create(['filters' => ['brand_id' => $this->brand->id]]);
    Report::factory()->create($scope);
    SavedText::factory()->create($scope);
    MediaAsset::factory()->for($this->user)->create();
    $site = app(SiteService::class)->create($this->user, $this->brand, 'UUID Site', 'uuid-props-site');
    app(SmartLinkService::class)->save($this->user, $this->brand, ['slug' => 'uuid-props-links', 'title' => 'UUID Links',
        'blocks' => [['type' => 'link', 'label' => 'Example', 'url' => 'https://example.test']]]);
    $design = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'UUID Design', 'document' => StudioDocument::blank()]);
    $fixtures = [
        'run' => bulkRunFixture($scope, $design)->uuid,
        'brand' => $this->brand->uuid,
        'network' => 'instagram',
        'id' => $campaign->uuid,
        'post' => $post->uuid,
        'site' => $site->uuid,
        'design' => $design->uuid,
    ];

    // El consentimiento OAuth exige la contraseña confirmada.
    $this->withoutExceptionHandling()->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()]);
    $visited = [];
    foreach (Route::getRoutes() as $entry) {
        $name = $entry->getName();
        $middleware = $entry->gatherMiddleware();
        if ($name === null || $entry->getControllerClass() === null || ! in_array('GET', $entry->methods(), true) || array_diff(['web', 'auth'], $middleware) !== []) {
            continue;
        }
        $action = $entry->getActionMethod();
        $method = new ReflectionMethod($entry->getControllerClass(), str_contains($action, '\\') ? '__invoke' : $action);
        $actionSource = implode('', array_slice(file($method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        // These entry points delegate the Inertia response to another controller method.
        $delegated = ['brands.posts.create', 'posts.edit', 'mcp.oauth.authorize'];
        if (! str_contains($actionSource, 'Inertia::render(') && ! in_array($name, $delegated, true)) {
            continue;
        }

        $params = array_intersect_key($fixtures, array_flip($entry->parameterNames()));
        if ($name === 'mcp.oauth.authorize') {
            $params = authorizeParams(oauthClient());
        }
        if ($name === 'verification.notice') {
            $this->actingAs(User::factory()->unverified()->create());
        }
        $response = $this->get(route($name, $params));
        $this->assertSame(200, $response->status(), $name);
        $page = $response->assertViewHas('page')->viewData('page');
        $props = json_decode(json_encode($page['props'], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        assertPublicIdentifiers($props, $name);
        $visited[$name] = $page['component'];

        if ($name === 'dashboard') {
            expect($props['auth']['user']['id'])->toBe($this->user->uuid)
                ->and($props['shell']['brands'][0]['id'])->toBe($this->brand->uuid);
        }
        if ($name === 'verification.notice') {
            $this->actingAs($this->user);
        }
    }

    expect($visited)->toHaveKeys(['dashboard', 'posts.edit', 'brands.posts.import.show', 'studio.designs.edit', 'sites.edit', 'mcp.oauth.authorize']);
    expect($visited['brands.posts.import.show'])->toBe('Posts/Import');
});

test('public identifier cursors conceal scope and reject tampering', function () {
    Post::factory()->for($this->user)->for($this->brand)->count(2)->create();
    $this->withToken($this->mcpKey($this->user));
    $path = '/api/v1/brands/'.$this->brand->getRouteKey().'/posts';
    $cursor = $this->getJson($path.'?limit=1')->assertOk()->json('next_cursor');
    expect($cursor)->toBeString()
        ->and(json_decode(base64_decode(strtr($cursor, '-_', '+/')), true))->not->toHaveKey('s');

    $tampered = ($cursor[0] === 'A' ? 'B' : 'A').substr($cursor, 1);
    $this->getJson($path.'?cursor='.urlencode($tampered))
        ->assertUnprocessable()->assertJsonValidationErrors('cursor');
});

test('public identifiers reject signed verification URLs containing integers', function () {
    $user = User::factory()->unverified()->create();
    $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(10), [
        'id' => $user->id, 'hash' => sha1($user->getEmailForVerification()),
    ]);

    $this->actingAs($user)->get($url)->assertNotFound();
});

test('public identifiers in workflow database notifications use UUIDs', function () {
    $notification = new PostWorkflowActivity('approval_requested', null, $this->brand->uuid, $this->brand->name, 'Review');
    $data = $notification->toArray($this->user);

    assertPublicIdentifiers($data);
    expect(Str::isUuid($data['brand_id']))->toBeTrue();
});

test('public identifiers are resolved when queued notifications are delivered', function () {
    $account = SocialAccount::factory()->for($this->user)->for($this->brand)->create();
    $notification = new ConnectionExpiring($account, 'Reconnect', now()->addDay()->toDateString());
    $restored = unserialize(serialize($notification));

    expect($restored->accountId)->toBe($account->id)->and($restored->brandId)->toBe($this->brand->id);
    $data = $restored->toArray($this->user);
    assertPublicIdentifiers($data);
    expect($data['social_account_id'])->toBe($account->uuid)
        ->and($data['brand_id'])->toBe($this->brand->uuid)
        ->and($data['url'])->toBe(route('brands.connections.index', $this->brand, false));
});

test('public identifiers migration rewrites stored notification links and references', function () {
    $post = Post::factory()->for($this->user)->for($this->brand)->create();
    $this->user->notify(new PostWorkflowActivity('approval_approved', $post->uuid, $this->brand->uuid, $this->brand->name, 'Review'));
    $row = $this->user->notifications()->firstOrFail();
    $row->update(['data' => [
        'type' => 'approval_approved',
        'post_id' => $post->id,
        'brand_id' => $this->brand->id,
        'url' => '/posts/'.$post->id.'/edit?brand_id='.$this->brand->id,
    ]]);

    $file = database_path('migrations/2026_12_04_100000_use_public_uuids_in_notifications.php');
    expect(is_file($file))->toBeTrue();
    $migration = require $file;
    $migration->up();
    $converted = $row->fresh()->data;
    assertPublicIdentifiers($converted);
    expect($converted['post_id'])->toBe($post->uuid)
        ->and($converted['brand_id'])->toBe($this->brand->uuid)
        ->and($converted['url'])->toBe('/posts/'.$post->uuid.'/edit?brand_id='.$this->brand->uuid);

    $migration->up();
    expect(json_decode(DB::table('notifications')->where('id', $row->id)->value('data'), true))->toBe($converted);
});

test('the UUID cut expires cached idempotency responses', function () {
    DB::table('idempotency_keys')->insert([
        'user_id' => $this->user->id, 'scope' => 'batch', 'key' => 'legacy-response',
        'request_hash' => str_repeat('a', 64), 'response' => '{"post_id":1}',
    ]);
    $file = database_path('migrations/2026_12_04_130000_clear_legacy_idempotency_responses.php');
    expect(is_file($file))->toBeTrue();

    $migration = require $file;
    $migration->up();
    $migration->up();

    expect(DB::table('idempotency_keys')->count())->toBe(0);
});
