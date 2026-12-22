<?php

use App\Analytics\Period;
use App\Analytics\SnapshotCollector;
use App\Connectors\Data\RefreshResult;
use App\Connectors\Google\YouTubeQuota;
use App\Connectors\Network;
use App\Enums\PostStatus;
use App\Jobs\PostFirstComment;
use App\Jobs\VerifyYouTubeResources;
use App\Models\AccountSnapshot;
use App\Models\Brand;
use App\Models\Competitor;
use App\Models\DataExport;
use App\Models\InboxComment;
use App\Models\Post;
use App\Models\PostMetricSnapshot;
use App\Models\PostTarget;
use App\Models\PublishAttempt;
use App\Models\Report;
use App\Models\SocialAccount;
use App\Notifications\ConnectionExpiring;
use App\Notifications\PostWorkflowActivity;
use App\Notifications\PublishFailed;
use App\Services\CompetitorService;
use App\Services\PublishOutcomes;
use App\Services\PublishRequestFactory;
use App\Services\Reports\ReportBlocks;
use App\Services\ReportService;
use App\Services\SocialAccountService;
use App\Services\YouTubeRetentionService;
use App\Support\HealthCheck;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->freezeSecond();
    $this->brand = Brand::factory()->create();
    $this->channel = SocialAccount::factory()->for($this->brand)->network(Network::YouTube)->create();
    $this->target = PostTarget::factory()->for(Post::factory()->for($this->brand))->status(PostStatus::Published)->create([
        'social_account_id' => $this->channel->id, 'network' => 'youtube', 'external_id' => 'video-A',
        'external_url' => 'https://youtu.be/video-A', 'text' => 'Original', 'published_at' => now(),
    ]);
    $this->metric = PostMetricSnapshot::withoutUserScope()->create([
        'user_id' => $this->brand->user_id, 'social_account_id' => $this->channel->id, 'post_target_id' => $this->target->id,
        'network' => 'youtube', 'date' => now(), 'metrics' => ['views' => 28],
    ]);
    $this->comment = InboxComment::factory()->for($this->brand)->create([
        'user_id' => $this->brand->user_id, 'social_account_id' => $this->channel->id, 'post_target_id' => $this->target->id,
        'network' => 'youtube', 'external_id' => 'reply-A', 'parent_external_id' => 'thread-A', 'post_external_id' => 'video-A',
    ]);
    $this->advance = function (int $days) {
        $this->travel($days)->days();
        $this->channel->update(['last_refreshed_at' => now()]);
    };
    Storage::fake(config('filesystems.media'));
    $this->makeReport = function (string $format, ?array $blocks = null) {
        $service = app(ReportService::class);
        $period = Period::make(today()->subDay()->toDateString(), today()->addDay()->toDateString());
        $report = $service->generate($service->create($this->brand->user, $this->brand, $format, $period, blocks: $blocks));
        expect($report->status)->toBe(Report::STATUS_READY);

        return $report;
    };
    $this->makeZip = fn () => DataExport::withoutUserScope()->forceCreate([
        'user_id' => $this->channel->user_id, 'status' => DataExport::STATUS_READY, 'source_account_ids' => [$this->channel->id],
    ]);
    $this->accountMetrics = fn () => AccountSnapshot::withoutUserScope()->create([
        'user_id' => $this->channel->user_id, 'social_account_id' => $this->channel->id, 'brand_id' => $this->brand->id,
        'network' => 'youtube', 'date' => now(), 'metrics' => ['views' => 500],
    ]);
    Http::preventStrayRequests();
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
});

test('missing uploaded video removes its history and remote metadata but keeps the local post', function () {
    ($this->advance)(26);
    Http::fake(['*channels*' => Http::response(['items' => [['id' => $this->channel->external_id, 'snippet' => ['title' => 'Canal']]]]), '*' => Http::response(['items' => []])]);
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    $this->assertModelMissing($this->metric);
    expect($this->target->refresh()->external_id)->toBeNull()->and($this->target->external_url)->toBeNull()->and($this->target->text)->toBe('Original');
});

test('channel and video verification preserves statistics and applies the comments list result', function (bool $deleted) {
    ($this->advance)(27);
    Http::fake([
        '*channels*' => Http::response(['items' => [['id' => $this->channel->external_id, 'snippet' => ['title' => 'Nuevo canal']]]]),
        '*videos*' => Http::response(['items' => [['id' => 'video-A', 'snippet' => ['channelId' => $this->channel->external_id]]]]),
        '*comments*' => Http::response(['items' => $deleted ? [] : [['id' => 'reply-A', 'snippet' => ['parentId' => 'thread-A', 'videoId' => 'video-A', 'textDisplay' => 'Editado']]]]),
    ]);
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    expect($this->target->refresh()->youtube_verified_at)->toEqual(now()->toDateTimeString())
        ->and($this->channel->refresh()->name)->toBe('Nuevo canal')
        ->and($this->metric->fresh()->metrics)->toBe(['views' => 28]);
    if ($deleted) {
        $this->assertModelMissing($this->comment);
    } else {
        expect($this->comment->refresh()->text)->toBe('Editado')->and($this->comment->youtube_verified_at)->toEqual(now()->toDateTimeString());
    }
})->with([true, false]);

test('quota exhaustion preserves data before the deadline and expires unverified data on day 29', function () {
    $unrelated = InboxComment::factory()->create();
    ($this->advance)(28);
    Http::fake();
    app(YouTubeQuota::class)->markExhausted();
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    $this->assertModelExists($this->metric);
    $this->assertModelExists($this->comment);
    ($this->advance)(1);
    app(YouTubeQuota::class)->markExhausted();
    $this->channel->forceFill(['youtube_verified_at' => now()])->save();
    Log::spy();
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    $this->assertModelMissing($this->metric);
    $this->assertModelMissing($this->comment);
    $this->assertModelExists($unrelated);
    Log::shouldHaveReceived('notice')->with('youtube.retention_removed', Mockery::type('array'))->atLeast()->once();
    Http::assertNothingSent();
});

test('third party history and posts expire independently of a recent profile sync', function () {
    $rival = Competitor::withoutUserScope()->forceCreate([
        'brand_id' => $this->brand->id, 'user_id' => $this->brand->user_id, 'social_account_id' => $this->channel->id,
        'network' => 'youtube', 'username' => 'rival', 'last_synced_at' => now(),
    ]);
    $base = ['user_id' => $rival->user_id, 'competitor_id' => $rival->id];
    DB::table('competitor_snapshots')->insert($base + ['date' => now()->toDateString(), 'followers_count' => 219]);
    DB::table('competitor_posts')->insert($base + ['uuid' => (string) Str::uuid7(), 'external_id' => 'stale', 'created_at' => now(), 'updated_at' => now()]);
    ($this->advance)(30);
    app(CompetitorService::class)->record($rival, ['username' => 'rival', 'followers_count' => 300, 'media_count' => 4]);
    Http::fake();
    app(YouTubeQuota::class)->markExhausted();
    $this->channel->forceFill(['youtube_verified_at' => now()])->save();
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    $this->assertDatabaseMissing('competitor_snapshots', $base + ['followers_count' => 219]);
    $this->assertDatabaseMissing('competitor_posts', $base);
    $this->assertModelExists($rival);
    ($this->advance)(30);
    app(YouTubeQuota::class)->markExhausted();
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    $this->assertModelMissing($rival);
});

test('expired OAuth authorization purges the connection before making resource requests', function () {
    $this->travel(30)->days();
    Http::fake(['*' => Http::response([], 503)]);
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    $this->assertModelMissing($this->metric);
    expect($this->channel->fresh()->consent_generation)->toBeGreaterThan(0);
    Http::assertNothingSent();
});

test('verification batches videos by 50 and discards a late response from withdrawn consent', function () {
    for ($i = 1; $i <= 50; $i++) {
        PostTarget::factory()->for(Post::factory()->for($this->brand))->status(PostStatus::Published)->create([
            'social_account_id' => $this->channel->id, 'network' => 'youtube', 'external_id' => "video-$i", 'published_at' => now(),
        ]);
    }
    ($this->advance)(25);
    $sizes = [];
    Http::fake(function (Request $request) use (&$sizes) {
        if (str_contains($request->url(), '/videos?')) {
            $ids = explode(',', $request['id']);
            $sizes[] = count($ids);
            if (count($sizes) === 2) {
                app(SocialAccountService::class)->disconnect($this->channel);
            }

            return Http::response(['items' => array_map(fn ($id) => ['id' => $id, 'snippet' => ['channelId' => $this->channel->external_id]], $ids)]);
        }

        return Http::response(['items' => [['id' => $this->channel->external_id, 'snippet' => ['title' => 'Canal']]]]);
    });
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    expect($sizes)->toBe([50, 1]);
    $this->assertModelMissing($this->metric);
    expect($this->target->fresh()->external_id)->toBeNull();
});

test('a successful OAuth refresh keeps the bound channel and its scheduled publications active', function () {
    $channelId = $this->channel->external_id;
    $this->travel(30)->days();
    app(SocialAccountService::class)->applyRefresh($this->channel, new RefreshResult('renewed'));
    $this->target->forceFill(['status' => PostStatus::Scheduled])->save();
    app(YouTubeQuota::class)->markExhausted();
    Http::fake();
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    expect($this->channel->refresh()->external_id)->toBe($channelId)
        ->and($this->channel->isActive())->toBeTrue()
        ->and($this->channel->username)->toBeNull()
        ->and($this->target->refresh()->status)->toBe(PostStatus::Scheduled);
    Http::assertNothingSent();
});

test('a deleted video loses its snapshots while a malformed channel response leaves the connection active', function () {
    ($this->advance)(26);
    Http::fake([
        '*channels*' => Http::response(['items' => [['bad' => true]]]),
        '*videos*' => Http::response(['items' => [['id' => 'video-A', 'snippet' => ['channelId' => $this->channel->external_id], 'status' => ['uploadStatus' => 'deleted']]]]),
        '*' => Http::response([], 503),
    ]);
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    $this->assertModelMissing($this->metric);
    expect($this->channel->refresh()->isActive())->toBeTrue();
});

test('a comment not found in a batch does not prevent verification of its neighbours', function () {
    $neighbour = InboxComment::factory()->for($this->brand)->create([
        'user_id' => $this->brand->user_id, 'social_account_id' => $this->channel->id, 'network' => 'youtube', 'external_id' => 'sibling',
    ]);
    ($this->advance)(26);
    Http::fake(function (Request $request) {
        if (! str_contains($request->url(), '/comments?')) {
            return Http::response([], 503);
        }
        if ($request['id'] !== 'sibling') {
            return Http::response(['error' => ['errors' => [['reason' => 'commentNotFound']]]], 404);
        }

        return Http::response(['items' => [['id' => 'sibling', 'snippet' => ['textDisplay' => 'Vigente']]]]);
    });
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    $this->assertModelMissing($this->comment);
    expect($neighbour->refresh()->text)->toBe('Vigente')->and($neighbour->youtube_verified_at)->toEqual(now()->toDateTimeString());
});

test('channel metadata refreshes after the quota reset with the same consent and video history', function () {
    $id = $this->channel->external_id;
    $generation = $this->channel->fresh()->consent_generation;
    ($this->advance)(30);
    $this->target->forceFill(['youtube_verified_at' => now()])->save();
    app(YouTubeQuota::class)->markExhausted();
    Http::fake(['*channels*' => Http::response(['items' => [['id' => $id, 'snippet' => ['title' => 'Restaurado']]]])]);
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    expect($this->channel->refresh()->external_id)->toBe($id);
    $this->assertModelExists($this->metric);
    ($this->advance)(1);
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    expect($this->channel->refresh()->external_id)->toBe($id)->and($this->channel->name)->toBe('Restaurado')
        ->and($this->channel->isActive())->toBeTrue()->and($this->channel->consent_generation)->toBe($generation);
});

test('a late post analytics response cannot recreate statistics for a video removed during collection', function () {
    ($this->advance)(26);
    Http::fake(function (Request $request) {
        if (str_contains($request->url(), '/reports')) {
            $this->artisan('youtube:enforce-retention')->assertSuccessful();

            return Http::response(['columnHeaders' => [['name' => 'views']], 'rows' => [[9]]]);
        }
        if (str_contains($request->url(), '/channels?')) {
            return Http::response(['items' => [['id' => $this->channel->external_id, 'snippet' => ['title' => 'Canal']]]]);
        }

        return Http::response(['items' => []]);
    });
    app(SnapshotCollector::class)->collectPostsBatch($this->channel->fresh(), 800, 0, PHP_FLOAT_MAX);
    $this->assertDatabaseMissing('post_metric_snapshots', ['post_target_id' => $this->target->id]);
});

test('the first sweep queues pre-migration videos and comments and allows five days for verification', function () {
    $migration = require database_path('migrations/2026_12_10_180000_add_youtube_resource_verification.php');
    // InnoDB puede sustituir el índice implícito de la FK por otro con el mismo prefijo.
    // Si lo hiciese, el rollback de esta migración ya no podría retirar ese índice.
    $verificationIndexes = collect(Schema::getIndexes('competitors'))->filter(fn ($index) => in_array('youtube_verified_at', $index['columns'], true));
    expect($verificationIndexes->contains(fn ($index) => $index['columns'][0] === 'social_account_id'))->toBeFalse();
    expect(collect(Schema::getIndexes('social_accounts'))->pluck('columns')->all())->not->toContain(['network', 'youtube_verified_at']);
    $sources = require database_path('migrations/2026_12_10_181000_track_youtube_sweep_and_report_sources.php');
    $sources->down();
    $migration->down();
    expect(Schema::hasColumn('inbox_comments', 'youtube_verified_at'))->toBeFalse();
    ($this->advance)(90);
    $this->comment->forceFill(['read_at' => now()])->save();
    $migration->up();
    $sources->up();
    expect($this->comment->fresh()->youtube_verified_at)->toBe(now()->subDays(25)->startOfDay()->toDateTimeString());
    ($this->advance)(12); // El scheduler se habilita mucho después de migrar.
    Cache::put(HealthCheck::HEARTBEAT_KEY, now()->timestamp);
    $this->artisan('app:health')->assertSuccessful();
    for ($day = 0; $day < 5; $day++) {
        Queue::fake();
        $this->artisan('youtube:enforce-retention')->assertSuccessful();
        Queue::assertPushed(VerifyYouTubeResources::class, fn ($job) => $job->resource === 'videos' && $job->ids === [$this->target->id]);
        Queue::assertPushed(VerifyYouTubeResources::class, fn ($job) => $job->resource === 'comments' && $job->ids === [$this->comment->id]);
        $this->assertModelExists($this->metric);
        $this->assertModelExists($this->comment);
        ($this->advance)(1);
    }
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    $this->assertModelMissing($this->metric);
    $this->assertModelMissing($this->comment);
});

test('publishing diagnostics expire while reports and verified statistics survive', function () {
    $target = $this->target;
    $attempt = PublishAttempt::withoutUserScope()->forceCreate([
        'user_id' => $target->user_id, 'post_target_id' => $target->id, 'attempt_no' => 1,
        'outcome' => 'transitorio', 'message' => 'Remote detail', 'started_at' => now(), 'finished_at' => now(),
    ]);
    $old = AccountSnapshot::withoutUserScope()->create([
        'user_id' => $this->channel->user_id, 'social_account_id' => $this->channel->id, 'brand_id' => $this->brand->id,
        'network' => 'youtube', 'date' => now(), 'metrics' => ['views' => 500],
    ]);
    $notice = $this->brand->user->notifications()->create([
        'id' => (string) Str::uuid(), 'type' => PublishFailed::class,
        'data' => (new PublishFailed($target, 'Remote detail'))->toArray($this->brand->user),
    ]);
    $connectionReminder = $this->brand->user->notifications()->create([
        'id' => (string) Str::uuid(), 'type' => ConnectionExpiring::class,
        'data' => ['social_account_id' => $this->channel->uuid, 'message' => 'Revisa tu conexión'],
    ]);
    $localNotice = $this->brand->user->notifications()->create([
        'id' => (string) Str::uuid(), 'type' => PostWorkflowActivity::class,
        'data' => ['post_target_id' => $target->uuid, 'network' => 'youtube', 'message' => 'Aprobación pendiente'],
    ]);
    $report = Report::factory()->for($this->brand)->create([
        'user_id' => $target->user_id, 'status' => 'ready', 'source_account_ids' => [$this->channel->id],
    ]);
    ($this->advance)(30);
    $this->target->forceFill(['youtube_verified_at' => now()])->save();
    $this->channel->forceFill(['youtube_verified_at' => now()])->save();
    $this->comment->delete();
    Http::fake();
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    expect($attempt->refresh()->message)->toBeNull()->and($old->fresh()->metrics)->toBe(['views' => 500]);
    $this->assertModelMissing($notice);
    $this->assertModelExists($localNotice);
    $this->assertModelExists($connectionReminder);
    $this->assertModelExists($report);
    $this->assertModelExists($this->metric);
    Http::assertNothingSent();
});

test('aging API progress without a video ID is scrubbed without removing local reconciliation safeguards', function () {
    $this->metric->delete();
    $this->target->forceFill(['external_id' => null, 'external_url' => null, 'progress' => ['reconcile' => ['pending' => true, 'reference' => 'old-api-reference']]])->save();
    ($this->advance)(30);
    $this->channel->forceFill(['youtube_verified_at' => now()])->save();
    Http::fake();
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    expect($this->target->refresh()->progress['reconcile'])->not->toHaveKey('reference')
        ->and($this->target->progress['reconcile']['progress']['require_complete_lookup'])->toBeTrue();
});

test('unattributed public competitor data cannot survive its deadline', function () {
    $rival = Competitor::withoutUserScope()->forceCreate([
        'brand_id' => $this->brand->id, 'user_id' => $this->brand->user_id, 'social_account_id' => null,
        'network' => 'youtube', 'username' => 'orphan', 'last_synced_at' => now(),
    ]);
    DB::table('competitor_posts')->insert(['user_id' => $rival->user_id, 'competitor_id' => $rival->id, 'uuid' => (string) Str::uuid7(), 'external_id' => 'video']);
    ($this->advance)(30);
    Http::fake();
    app(YouTubeQuota::class)->markExhausted();
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    $this->assertModelMissing($rival);
    $this->assertDatabaseMissing('competitor_posts', ['competitor_id' => $rival->id]);
});

test('daily expiry runs with a stopped queue and video jobs use local account and target IDs', function () {
    Queue::fake();
    ($this->advance)(25);
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    Queue::assertPushedOn('metrics', VerifyYouTubeResources::class, fn ($job) => $job->resource === 'videos' && $job->ids === [$this->target->id] && $job->accountId === $this->channel->id);
    ($this->advance)(5);
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    $this->assertModelMissing($this->metric);
    $this->assertModelMissing($this->comment);
});

test('an exhausted inbox allowance cannot spend project units or prevent a video check', function () {
    config(['social.inbox.youtube_daily_units' => 0]);
    ($this->advance)(25);
    Http::fake([
        '*channels*' => Http::response(['items' => [['id' => $this->channel->external_id, 'snippet' => ['title' => 'Canal']]]]),
        '*videos*' => Http::response(['items' => [['id' => 'video-A', 'snippet' => ['channelId' => $this->channel->external_id]]]]),
    ]);
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    expect($this->target->refresh()->youtube_verified_at)->toBe(now()->toDateTimeString())
        ->and(app(YouTubeQuota::class)->used())->toBe(2);
    $this->assertModelExists($this->comment);
    Http::assertSentCount(2);
});

test('a failed queue dispatch cannot prevent local expiry for the remaining resources', function () {
    ($this->advance)(30);
    $this->channel->forceFill(['youtube_verified_at' => now()->subDays(26)])->save();
    Bus::shouldReceive('dispatch')->andThrow(new RuntimeException('Queue unavailable'));
    Log::spy();
    $this->artisan('youtube:enforce-retention')->assertFailed();
    $this->assertModelMissing($this->metric);
    $this->assertModelMissing($this->comment);
    Log::shouldHaveReceived('notice')->with('youtube.retention_dispatch_failed', Mockery::type('array'))->once();
});

test('a missing channel in a complete channels list purges the grant and its data', function () {
    ($this->advance)(25);
    Http::fake(['*channels*' => Http::response(['items' => [['id' => 'different', 'snippet' => ['title' => 'Otro']]]])]);
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    expect($this->channel->refresh()->needsReconnection())->toBeTrue()
        ->and($this->channel->external_id)->toStartWith('revoked:');
    $this->assertModelMissing($this->metric);
    $this->assertModelMissing($this->comment);
});

test('active publishing work is neither queued nor scrubbed at expiry', function (PostStatus $status) {
    $this->target->forceFill(['status' => $status, 'external_reference' => 'upload-session'])->save();
    Queue::fake();
    ($this->advance)(25);
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    Queue::assertNotPushed(VerifyYouTubeResources::class, fn ($job) => $job->resource === 'videos');
    ($this->advance)(5);
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    expect($this->target->refresh()->status)->toBe($status)->and($this->target->external_reference)->toBe('upload-session');
})->with([PostStatus::Scheduled, PostStatus::Publishing, PostStatus::Processing]);

test('persisting YouTube publish progress or a remote error stamps its acquisition time', function (string $operation) {
    $this->target->forceFill(['status' => PostStatus::Publishing, 'attempts' => 1])->save();
    $outcomes = app(PublishOutcomes::class);
    match ($operation) {
        'checkpoint' => app(PublishRequestFactory::class)->make($this->target, $this->channel)->checkpoint('reference', ['step' => 1]),
        'transient' => $outcomes->transient($this->target, 'detail', 'retry'),
        'awaitingReconnection' => $outcomes->awaitingReconnection($this->target, 'detail'),
        'quota' => $outcomes->quota($this->target, 'detail', now()->addDay()),
        'stillProcessing' => $outcomes->stillProcessing($this->target, extra: ['error_message' => 'detail']),
        'failed' => $outcomes->failed($this->target, 'error', 'detail'),
    };
    expect($this->target->refresh()->youtube_verified_at)->toBe(now()->toDateTimeString());
})->with(['checkpoint', 'transient', 'awaitingReconnection', 'quota', 'stillProcessing', 'failed']);

test('YouTube competitor expiry preserves a generated report with channel KPIs and Instagram competitors', function () {
    ($this->accountMetrics)();
    $rival = Competitor::withoutUserScope()->forceCreate([
        'brand_id' => $this->brand->id, 'user_id' => $this->brand->user_id, 'social_account_id' => $this->channel->id,
        'network' => 'youtube', 'username' => 'rival',
    ]);
    $instagram = SocialAccount::factory()->for($this->brand)->network(Network::Instagram)->create();
    Competitor::withoutUserScope()->forceCreate([
        'brand_id' => $this->brand->id, 'user_id' => $this->brand->user_id, 'social_account_id' => $instagram->id,
        'network' => 'instagram', 'username' => 'rival-instagram',
    ]);
    $report = ($this->makeReport)('pdf', ReportBlocks::normalize([['type' => 'kpis'], ['type' => 'competitors']]));
    expect($report->source_account_ids)->toContain($this->channel->id, $instagram->id);
    $zip = ($this->makeZip)();
    ($this->advance)(30);
    foreach ([$this->channel, $this->comment, $this->target] as $resource) {
        $resource->forceFill(['youtube_verified_at' => now()])->save();
    }
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    $this->assertModelMissing($rival);
    $this->assertModelExists($report);
    expect($report->refresh()->competitor_network)->toBe('instagram')
        ->and($zip->refresh()->status)->toBe(DataExport::STATUS_READY);
});

test('comment removal expires only ZIPs containing own comments', function (bool $own, int $days) {
    $this->comment->forceFill(['is_own' => $own])->save();
    ($this->accountMetrics)();
    $report = ($this->makeReport)('csv');
    $zip = ($this->makeZip)();
    ($this->advance)($days);
    Http::fake(['*comments*' => Http::response(['items' => []])]);
    app(YouTubeRetentionService::class)->verify($this->channel->id, 0, 'comments', [$this->comment->id]);
    $this->assertModelMissing($this->comment);
    $this->assertModelExists($report);
    expect($zip->refresh()->status)->toBe($own ? DataExport::STATUS_EXPIRED : DataExport::STATUS_READY);
})->with([true, false])->with([25, 29]);

test('video removal withdraws the rendered highlights and preserves independent channel KPIs and other highlights', function (int $days) {
    config(['reports.top_posts' => 1]);
    ($this->accountMetrics)();
    $affected = ($this->makeReport)('csv');
    $kpis = ($this->makeReport)('pdf', ReportBlocks::normalize([['type' => 'kpis']]));
    $other = $this->target->replicate(['uuid']);
    $other->post_id = Post::factory()->for($this->brand)->create()->id;
    $other->external_id = 'video-B';
    $other->save();
    $metric = $this->metric->replicate();
    $metric->forceFill(['post_target_id' => $other->id, 'metrics' => ['views' => 999]])->save();
    $different = ($this->makeReport)('pdf', ReportBlocks::normalize([['type' => 'top_posts']]));
    $zip = ($this->makeZip)();
    ($this->advance)($days);
    Http::fake(['*videos*' => Http::response(['items' => []])]);
    app(YouTubeRetentionService::class)->verify($this->channel->id, 0, 'videos', [$this->target->id]);
    $this->assertModelMissing($affected);
    $this->assertModelExists($kpis);
    $this->assertModelExists($different);
    expect($zip->refresh()->status)->toBe(DataExport::STATUS_EXPIRED);
})->with([25, 29]);

test('legacy PDF with the removed highlight expires while a legacy KPI block survives', function () {
    ($this->accountMetrics)();
    $highlight = ($this->makeReport)('pdf', ReportBlocks::normalize([['type' => 'top_posts']]));
    $kpis = ($this->makeReport)('pdf', ReportBlocks::normalize([['type' => 'kpis']]));
    foreach ([$highlight, $kpis] as $legacy) {
        $legacy->forceFill(['highlight_target_uuids' => null])->save();
    }
    ($this->advance)(29);
    app(YouTubeRetentionService::class)->verify($this->channel->id, 0, 'videos', [$this->target->id]);
    $this->assertModelMissing($highlight);
    $this->assertModelExists($kpis);
});

test('a target with only an expired diagnostic and a third-party comment preserves its ZIP', function () {
    $this->metric->delete();
    $this->target->forceFill(['external_id' => null, 'external_url' => null, 'error_message' => 'Remote detail'])->save();
    $this->comment->forceFill(['is_own' => false])->save();
    $zip = ($this->makeZip)();
    ($this->advance)(29);
    app(YouTubeRetentionService::class)->verify($this->channel->id, 0, 'videos', [$this->target->id]);
    $this->assertModelMissing($this->comment);
    expect($zip->refresh()->status)->toBe(DataExport::STATUS_READY);
});

test('a pending quota retry deduplicates the same verification batch across sweeps', function () {
    config(['queue.default' => 'database']);
    $enqueue = fn ($account, $generation, $resource, $ids) => VerifyYouTubeResources::dispatch($account, $generation, $resource, $ids);
    $enqueue(9, 0, 'videos', [2, 1]);
    $job = Queue::connection()->pop('metrics');
    $job->release(3600);
    $enqueue(9, 0, 'videos', [1, 2]);
    expect(DB::table('jobs')->count())->toBe(1);
    $enqueue(10, 0, 'videos', [1, 2]);
    $enqueue(9, 1, 'videos', [1, 2]);
    $enqueue(9, 0, 'comments', [1, 2]);
    $enqueue(9, 0, 'videos', [2, 3]);
    expect(DB::table('jobs')->count())->toBe(5);
    $this->travel(1)->day();
    $enqueue(9, 0, 'videos', [1, 2]);
    expect(DB::table('jobs')->count())->toBe(6);
});

test('refreshing changed comment metadata preserves its report and its omitted video reference', function () {
    ($this->advance)(25);
    $report = Report::factory()->for($this->brand)->create(['user_id' => $this->channel->user_id, 'status' => 'ready', 'source_account_ids' => [$this->channel->id]]);
    Http::fake(['*comments*' => Http::response(['items' => [['id' => 'reply-A', 'snippet' => ['textDisplay' => 'Actualizado']]]])]);
    app(YouTubeRetentionService::class)->verify($this->channel->id, 0, 'comments', [$this->comment->id]);
    expect($this->comment->refresh()->text)->toBe('Actualizado')->and($this->comment->post_external_id)->toBe('video-A');
    $this->assertModelExists($report);
});

test('a quota-limited verification is released until the Pacific reset', function (string $source) {
    ($this->advance)(25);
    if ($source === 'project') {
        app(YouTubeQuota::class)->markExhausted();
    } else {
        config(['social.youtube.retention_daily_units' => 0]);
    }
    Http::fake();
    $job = (new VerifyYouTubeResources($this->channel->id, 0, 'videos', [$this->target->id]))->withFakeQueueInteractions();
    $job->handle(app(YouTubeRetentionService::class));
    $job->assertReleased(app(YouTubeQuota::class)->resetsAt());
    Http::assertNothingSent();
    if ($source === 'retention') {
        expect(app(YouTubeQuota::class)->used())->toBe(0);
    }
})->with(['project', 'retention']);

test('the daily check runs in the background after the Pacific quota reset', function () {
    $event = collect(Schedule::events())->first(fn ($e) => str_contains($e->command ?? '', 'youtube:enforce-retention'));
    expect($event->expression)->toBe('15 8 * * *')->and($event->timezone)->toBe('UTC')
        ->and($event->withoutOverlapping)->toBeTrue()->and($event->expiresAt)->toBe(120)->and($event->runInBackground)->toBeTrue();
});

test('an exception on one account preserves the previous heartbeat and the next account still runs', function () {
    Queue::fake();
    $other = SocialAccount::factory()->for($this->brand)->network(Network::YouTube)->create();
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    $lastComplete = now()->toDateTimeString();
    ($this->advance)(26);
    $other->update(['last_refreshed_at' => now()]);
    // Simula un fallo local de la primera cuenta al bloquearla, fuera del despacho de jobs.
    SocialAccount::retrieved(function (SocialAccount $row) {
        if ($row->id === $this->channel->id && DB::transactionLevel() > 1) {
            throw new RuntimeException('Account unavailable');
        }
    });
    Log::spy();
    $this->artisan('youtube:enforce-retention')->assertFailed();
    expect(DB::table('youtube_retention_status')->value('completed_at'))->toBe($lastComplete);
    Queue::assertPushed(VerifyYouTubeResources::class, fn ($job) => $job->accountId === $other->id);
    Log::shouldHaveReceived('error')->with('youtube.retention_account_failed', Mockery::type('array'))->once();
    Cache::put(HealthCheck::HEARTBEAT_KEY, now()->timestamp);
    $this->artisan('app:health')->expectsOutputToContain('youtube_retention')->assertFailed();
});

test('app health fails only after more than 26 hours since a complete sweep', function () {
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    $this->travel(26)->hours();
    Cache::put(HealthCheck::HEARTBEAT_KEY, now()->timestamp);
    $this->artisan('app:health')->assertSuccessful();
    $this->travel(1)->seconds();
    $this->artisan('app:health')->expectsOutputToContain('youtube_retention')->assertFailed();
});

test('a later YouTube first-comment error records the time it was received', function () {
    $this->target->forceFill(['first_comment' => 'Comentario', 'first_comment_status' => 'pendiente',
        'youtube_verified_at' => now()->subDay()])->save();
    $this->channel->forceFill(['scopes' => ['https://www.googleapis.com/auth/youtube.force-ssl']])->save();
    Http::fake(['*commentThreads*' => Http::response(['error' => ['errors' => [['reason' => 'commentsDisabled']]]], 403)]);
    app()->call([new PostFirstComment($this->target->id), 'handle']);
    expect($this->target->refresh()->first_comment_error)->not->toBeNull()
        ->and($this->target->youtube_verified_at)->toBe(now()->toDateTimeString());
});

test('cleaning a target with only an old diagnostic preserves copies', function () {
    $this->metric->delete();
    $this->comment->delete();
    $this->target->forceFill(['external_id' => null, 'external_url' => null, 'error_message' => 'Remote detail'])->save();
    $report = Report::factory()->for($this->brand)->create(['user_id' => $this->channel->user_id, 'status' => 'ready', 'source_account_ids' => [$this->channel->id]]);
    ($this->advance)(25);
    $this->channel->forceFill(['youtube_verified_at' => now()])->save();
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    expect($this->target->refresh()->error_message)->toBe('Remote detail');
    ($this->advance)(4);
    $this->channel->forceFill(['youtube_verified_at' => now()])->save();
    $this->artisan('youtube:enforce-retention')->assertSuccessful();
    expect($this->target->refresh()->error_message)->toBeNull();
    $this->assertModelExists($report);
});
