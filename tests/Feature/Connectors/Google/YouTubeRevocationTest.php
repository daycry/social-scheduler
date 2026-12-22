<?php

use App\Analytics\SnapshotCollector;
use App\Connectors\ConnectorRegistry;
use App\Connectors\Data\ConnectionCandidate;
use App\Connectors\Google\YouTubeResumableUpload;
use App\Connectors\Network;
use App\Enums\PostStatus;
use App\Jobs\DeleteWithdrawnArtifact;
use App\Jobs\PollPublishStatus;
use App\Jobs\RefreshSocialAccount;
use App\Jobs\RefreshTokens;
use App\Models\AccountSnapshot;
use App\Models\Brand;
use App\Models\DataExport;
use App\Models\InboxComment;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostMetricSnapshot;
use App\Models\PostTarget;
use App\Models\Report;
use App\Models\SocialAccount;
use App\Notifications\AsyncJobFailed;
use App\Notifications\GoalAlert;
use App\Notifications\ReconnectRequired;
use App\Services\Posts\PostScheduling;
use App\Services\Reports\PdfRenderer;
use App\Services\ReportService;
use App\Services\SocialAccountService;
use App\Services\YouTubeDataService;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->brand = Brand::factory()->create();
    $this->account = SocialAccount::factory()->for($this->brand)->network(Network::YouTube)->create([
        'external_id' => 'UC-demo', 'name' => 'Canal original', 'username' => '@original',
        'access_token' => 'G-ACCESS', 'refresh_token' => 'G-REFRESH', 'token_expires_at' => now(),
    ]);
    Notification::fake();
    Http::preventStrayRequests();
});

test('disconnect submits the available Google token before removing credentials', function ($refresh, $access, $expected, $status) {
    $this->account->update(['refresh_token' => $refresh, 'access_token' => $access]);
    Log::spy();
    $baseline = DB::transactionLevel();
    $level = null;
    Http::fake(function () use ($status, &$level) {
        $level = DB::transactionLevel();
        expect($this->account->fresh()->isActive())->toBeTrue();

        return Http::response($status === 400 ? ['error' => 'invalid_token'] : '', $status);
    });

    $this->actingAs($this->brand->user)->delete(route('brands.connections.destroy', [$this->brand, $this->account], false))->assertRedirect();

    Http::assertSent(fn (Request $r) => $r->url() === 'https://oauth2.googleapis.com/revoke'
        && $r->method() === 'POST' && $r->hasHeader('Content-Type', 'application/x-www-form-urlencoded')
        && $r->data() === ['token' => $expected]);
    expect($level)->toBe($baseline);
    Log::shouldNotHaveReceived('warning');
    expect($this->account->fresh()->status)->toBe(SocialAccount::STATUS_DISCONNECTED);
})->with([
    ['G-REFRESH', 'G-ACCESS', 'G-REFRESH', 200],
    ['G-REFRESH', null, 'G-REFRESH', 200],
    [null, 'G-ACCESS', 'G-ACCESS', 200],
    ['G-REFRESH', 'G-ACCESS', 'G-REFRESH', 400],
]);

test('a failed Google revoke logs safe context and completes local disconnection', function (bool $offline) {
    Http::fake(['*' => $offline ? Http::failedConnection('G-REFRESH') : Http::response(['error' => 'G-ACCESS'], 400)]);
    Log::spy();

    app(SocialAccountService::class)->disconnect($this->account);

    expect($this->account->refresh()->access_token)->toBeNull()->and($this->account->refresh_token)->toBeNull()
        ->and($this->account->status)->toBe(SocialAccount::STATUS_DISCONNECTED);
    Log::shouldHaveReceived('warning')->withArgs(fn ($event, $context) => $event === 'connections.revoke_failed'
        && $context['account_id'] === $this->account->id && $context['network'] === 'youtube'
        && ! str_contains(json_encode($context), 'G-'))->once();
})->with([true, false]);

function youtubeSnapshot(SocialAccount $account): AccountSnapshot
{
    return AccountSnapshot::withoutUserScope()->create([
        'user_id' => $account->user_id, 'brand_id' => $account->brand_id, 'social_account_id' => $account->id,
        'network' => 'youtube', 'date' => now()->toDateString(), 'metrics' => ['views' => 24],
    ]);
}

test('loss of YouTube consent erases API data and keeps the original publishing destination on reauthorization', function (string $trigger) {
    Storage::fake(config('filesystems.media'));
    $account = $this->account;
    $original = youtubeSnapshot($account);
    $other = SocialAccount::factory()->for($this->brand)->network(Network::YouTube)->create(['token_expires_at' => now()->addHour()->addDay(), 'last_refreshed_at' => now()]);
    $unrelated = youtubeSnapshot($other);
    $post = Post::factory()->for($this->brand)->create();
    $asset = MediaAsset::factory()->video()->create(['user_id' => $account->user_id]);
    Storage::disk($asset->disk)->put($asset->path, 'original');
    DB::table('post_media')->insert(['post_id' => $post->id, 'media_asset_id' => $asset->id]);
    $target = PostTarget::factory()->for($post)->create([
        'social_account_id' => $account->id, 'network' => 'youtube', 'text' => 'Mi texto',
        'external_id' => 'video-id', 'external_url' => 'https://youtu.be/video-id', 'progress' => ['video' => 'video-id'],
        'first_comment' => 'Mi comentario', 'first_comment_external_id' => 'reply-id',
    ]);
    $metrics = PostMetricSnapshot::withoutUserScope()->create([
        'user_id' => $account->user_id, 'social_account_id' => $account->id, 'post_target_id' => $target->id,
        'network' => 'youtube', 'date' => now(), 'metrics' => ['views' => 15],
    ]);
    $comment = InboxComment::factory()->create([
        'user_id' => $account->user_id, 'brand_id' => $account->brand_id, 'social_account_id' => $account->id, 'network' => 'youtube',
    ]);
    $competitor = DB::table('competitors')->insertGetId([
        'user_id' => $account->user_id, 'brand_id' => $account->brand_id, 'social_account_id' => $account->id,
        'network' => 'youtube', 'username' => 'rival', 'uuid' => (string) Str::uuid7(),
    ]);
    DB::table('competitor_snapshots')->insert(['user_id' => $account->user_id, 'competitor_id' => $competitor, 'date' => now()]);
    DB::table('competitor_posts')->insert(['user_id' => $account->user_id, 'competitor_id' => $competitor, 'uuid' => (string) Str::uuid7(), 'external_id' => 'rival-video']);
    $report = Report::factory()->for($this->brand)->create(['user_id' => $account->user_id, 'path' => 'reports/mixed.csv']);
    Storage::disk(config('filesystems.media'))->put($report->path, 'counts');
    $target->forceFill(['progress' => ['phase' => 'uploading', YouTubeResumableUpload::SESSION => 'session']])->save();

    if ($trigger === 'disconnect') {
        Http::fake(['*' => Http::response('', 200)]);
        app(SocialAccountService::class)->disconnect($account);
        expect($account->fresh()->status)->toBe(SocialAccount::STATUS_DISCONNECTED);
    } else {
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);
        (new RefreshTokens)->handle(app(ConnectorRegistry::class));
        expect($account->fresh()->needsReconnection())->toBeTrue();
        Notification::assertSentTo($this->brand->user, ReconnectRequired::class);
        Http::assertSentCount(1);
    }

    $this->assertModelMissing($original);
    $this->assertModelExists($unrelated);
    $this->assertModelMissing($metrics);
    $this->assertModelMissing($comment);
    $this->assertDatabaseMissing('competitors', ['id' => $competitor]);
    $this->assertDatabaseMissing('competitor_snapshots', ['competitor_id' => $competitor]);
    $this->assertDatabaseMissing('competitor_posts', ['competitor_id' => $competitor]);
    $this->actingAs($this->brand->user)->get(route('reports.index', ['brand_id' => $this->brand->uuid]))
        ->assertOk()->assertInertia(fn ($page) => $page->component('Reports/Index')->has('reports', 0));
    $this->assertModelMissing($report);
    Storage::disk(config('filesystems.media'))->assertMissing('reports/mixed.csv');
    $this->assertModelExists($post);
    $this->assertDatabaseHas('post_media', ['post_id' => $post->id, 'media_asset_id' => $asset->id]);
    Storage::disk($asset->disk)->assertExists($asset->path);
    expect($target->refresh()->external_id)->toBeNull()->and($target->external_url)->toBeNull()->and($target->progress)->toBeNull()
        ->and($target->first_comment_external_id)->toBeNull()->and($target->text)->toBe('Mi texto')->and($target->first_comment)->toBe('Mi comentario');
    expect($account->refresh()->name)->toBe('Canal de YouTube desconectado ('.substr($account->uuid, -8).')');
    expect($account->external_id)->not->toBe('UC-demo')->and($account->username)->toBeNull()
        ->and($account->access_token)->toBeNull()->and($account->refresh_token)->toBeNull();
    config(['social.analytics.backfill_on_connect' => false]);
    $connected = app(SocialAccountService::class)->connect($this->brand->user, $this->brand, new ConnectionCandidate(
        Network::YouTube, 'UC-demo', 'Nuevo nombre', '@nuevo', 'NEW', 'NEW-R',
    ));
    expect($connected->id)->toBe($account->id)->and($connected->id)->toBe($target->social_account_id)
        ->and($connected->external_id)->toBe('UC-demo')->and($connected->isActive())->toBeTrue();
})->with(['disconnect', 'invalid_grant']);

test('scheduled verification covers legacy YouTube accounts outside the ordinary refresh window', function (string $state) {
    $account = $this->account;
    $account->forceFill(['status' => $state, 'token_expires_at' => null, 'last_refreshed_at' => now()->subDays(2)])->save();
    $snapshot = youtubeSnapshot($account);
    Http::fake(['*' => Http::response(['error' => 'invalid_grant'], 400)]);
    (new RefreshTokens)->handle(app(ConnectorRegistry::class));

    $this->assertModelMissing($snapshot);
    Http::assertSentCount($state === SocialAccount::STATUS_DISCONNECTED ? 0 : 1);
})->with(SocialAccount::STATUSES);

test('a late analytics response cannot restore data after YouTube disconnects', function () {
    $observed = $this->account->fresh();
    Http::fake(function (Request $request) {
        if (str_contains($request->url(), 'reports')) {
            app(SocialAccountService::class)->disconnect($this->account);
        }

        return Http::response(['columnHeaders' => [['name' => 'views']], 'rows' => [[100]]]);
    });
    app(SnapshotCollector::class)->collectAccount($observed, now()->subDays(4));
    $this->assertDatabaseMissing('account_snapshots', ['social_account_id' => $observed->id]);
});

test('a temporary Google refresh error retains channel statistics', function () {
    Http::fake(['*' => Http::response([], 503)]);
    $snapshot = youtubeSnapshot($this->account);
    (new RefreshTokens)->handle(app(ConnectorRegistry::class));
    $this->assertModelExists($snapshot);
    expect($this->account->refresh()->isActive())->toBeTrue()->and($this->account->refresh_failures)->toBe(1);

});

test('a manually entered publication URL survives disconnection', function () {
    $post = Post::factory()->for($this->brand)->create();
    $target = PostTarget::factory()->for($post)->create([
        'social_account_id' => $this->account->id, 'network' => 'youtube', 'manual' => true, 'external_url' => 'https://youtu.be/my-link',
    ]);
    Http::fake();
    app(SocialAccountService::class)->disconnect($this->account);
    expect($target->fresh()->external_url)->toBe('https://youtu.be/my-link');
});

test('revocation retains aggregate goal readings and cancels an export already assembling a copy', function () {
    $account = $this->account;
    $goal = DB::table('goals')->insertGetId([
        'uuid' => (string) Str::uuid7(), 'user_id' => $account->user_id, 'brand_id' => $account->brand_id,
        'kind' => 'milestone', 'metric' => 'followers', 'name' => 'Mi meta', 'threshold' => 3, 'last_value' => 25,
    ]);
    $export = DataExport::withoutUserScope()->create(['user_id' => $account->user_id, 'status' => 'processing', 'in_progress' => true]);
    Http::fake();
    app(SocialAccountService::class)->disconnect($account);
    $this->assertDatabaseHas('goals', ['id' => $goal, 'name' => 'Mi meta', 'last_value' => 25]);
    expect($export->fresh()?->in_progress)->toBeNull();
});

test('a shared YouTube grant is revoked only on the last brand and the account page identifies its siblings', function () {
    $otherBrand = Brand::factory()->for($this->brand->user)->create();
    $other = SocialAccount::factory()->for($otherBrand)->network(Network::YouTube)->requiresReconnection()->create(['external_id' => $this->account->external_id]);
    SocialAccount::factory()->network(Network::YouTube)->create(['external_id' => $this->account->external_id]);
    $snapshot = youtubeSnapshot($other);
    Http::fake();
    Log::spy();
    $accounts = app(SocialAccountService::class);
    $this->actingAs($this->brand->user)->get(route('brands.connections.index', $this->brand))
        ->assertInertia(fn ($page) => $page->where('accounts.0.shared_channel_brands', [$otherBrand->name]));
    $accounts->disconnect($this->account);
    Http::assertNothingSent();
    Log::shouldHaveReceived('notice')->with('youtube.shared_channel_retained', ['account_id' => $this->account->id])->once();
    $this->assertModelExists($snapshot);
    $accounts->disconnect($other);
    Http::assertSentCount(1);
});

test('YouTube allows writes on the same consent pending reconnect and logs discarded generations', function () {
    $observed = $this->account->fresh();
    $this->account->update(['status' => SocialAccount::STATUS_RECONNECT]);
    expect(YouTubeDataService::whileAuthorized($observed, fn () => 12))->toBe(12);
    Log::spy();
    $this->account->increment('consent_generation');
    expect(YouTubeDataService::whileAuthorized($observed, fn () => 12))->toBeNull();
    Log::shouldHaveReceived('notice')->with('youtube.consent_write_discarded', ['account_id' => $observed->id])->once();
});

test('YouTube logs each purge and the invalid grant without credentials', function (string $trigger) {
    Http::fake(['*' => Http::response(['error' => 'invalid_grant'], $trigger === 'disconnect' ? 200 : 400)]);
    Log::spy();
    if ($trigger === 'disconnect') {
        app(SocialAccountService::class)->disconnect($this->account);
    } else {
        (new RefreshTokens)->handle(app(ConnectorRegistry::class));
        Log::shouldHaveReceived('notice')->with('youtube.invalid_grant', ['account_id' => $this->account->id])->once();
    }
    Log::shouldHaveReceived('notice')->with('youtube.consent_purged', ['account_id' => $this->account->id, 'trigger' => $trigger])->once();
})->with(['disconnect', 'invalid_grant']);

test('purging an in-flight YouTube target leaves a failed destination with a safe retry', function (PostStatus $status) {
    $post = Post::factory()->for($this->brand)->create(['scheduled_at' => now()->subHour()]);
    $target = PostTarget::factory()->for($post)->create([
        'social_account_id' => $this->account->id, 'network' => 'youtube', 'content_type' => 'youtube_video',
        'status' => $status, 'attempts' => 1, 'external_reference' => 'private-video',
    ]);
    Http::fake();
    app(SocialAccountService::class)->disconnect($this->account);
    expect($target->refresh()->status)->toBe(PostStatus::Failed)
        ->and($post->fresh()->status)->toBe(PostStatus::Failed)
        ->and($target->error_message)->toBe('Comprueba en YouTube si el vídeo llegó a publicarse antes de reintentar')
        ->and($target->error_code)->toBe('youtube_consentimiento_retirado')->and($target->external_reference)->toBeNull();
    Bus::fake();
    app(PostScheduling::class)->retryFailed($post);
    expect($target->refresh()->progress['reconcile']['pending'])->toBeTrue();
})->with([PostStatus::Publishing, PostStatus::Processing]);

test('legacy copies pre-dating this grant survive alongside other competitors', function () {
    $old = Report::factory()->for($this->brand)->create(['user_id' => $this->account->user_id, 'status' => 'ready', 'created_at' => now()->subDay()]);
    $zip = DataExport::withoutUserScope()->create(['user_id' => $this->account->user_id, 'status' => 'ready', 'expires_at' => now()->addDay()]);
    $zip->forceFill(['created_at' => now()->subDay()])->save();
    $other = SocialAccount::factory()->for($this->brand)->network(Network::YouTube)->create();
    $competitor = DB::table('competitors')->insertGetId([
        'user_id' => $other->user_id, 'brand_id' => $other->brand_id, 'social_account_id' => $other->id,
        'network' => 'youtube', 'username' => 'other', 'uuid' => (string) Str::uuid7(),
    ]);
    Http::fake();
    app(SocialAccountService::class)->disconnect($this->account);
    expect($old->fresh()?->status)->toBe('ready')->and($zip->fresh()?->expires_at->isFuture())->toBeTrue();
    $this->assertDatabaseHas('competitors', ['id' => $competitor]);
});

test('each traced artifact is withdrawn only when it contains this account', function () {
    $account = $this->account;
    $other = SocialAccount::factory()->for($this->brand)->create();
    $disk = Storage::fake('local');
    config(['filesystems.media' => 'local', 'exports.disk' => 'local']);
    $copies = [];
    foreach ([[$account->id, $other->id], [$other->id], []] as $i => $ids) {
        $report = Report::factory()->for($this->brand)->create(['user_id' => $account->user_id, 'status' => 'ready', 'path' => "reports/$i.csv"]);
        $export = DataExport::withoutUserScope()->create(['user_id' => $account->user_id, 'status' => 'ready', 'path' => "full-exports/$i.zip", 'expires_at' => now()->addDay()]);
        foreach ([$report, $export] as $copy) {
            $copy->forceFill(['source_account_ids' => $ids])->save();
            $disk->put($copy->path, 'data');
            $copies[] = [$copy, $i === 0];
        }
    }
    Http::fake();
    app(SocialAccountService::class)->disconnect($account);
    foreach ($copies as [$copy, $affected]) {
        expect($disk->exists($copy->path))->toBe(! $affected);
        if (! $affected) {
            expect($copy->fresh()->status)->toBe('ready');
        }
    }
});

test('YouTube labels purged accounts independently of their API name', function () {
    Http::fake();
    app(SocialAccountService::class)->disconnect($this->account);
    expect($this->account->fresh()->name)->toBe('Canal de YouTube desconectado ('.substr($this->account->uuid, -8).')');
});

test('a shared channel disconnect does not call Google', function () {
    $brand = Brand::factory()->for($this->brand->user)->create();
    SocialAccount::factory()->for($brand)->network(Network::YouTube)->create(['external_id' => $this->account->external_id]);
    Http::fake();
    app(SocialAccountService::class)->disconnect($this->account);
    Http::assertNothingSent();
});

test('competitor consent migration discards old YouTube rows only', function () {
    $base = ['user_id' => $this->account->user_id, 'brand_id' => $this->brand->id, 'social_account_id' => $this->account->id, 'username' => 'one'];
    foreach (['youtube', 'instagram'] as $network) {
        DB::table('competitors')->insert($base + ['uuid' => (string) Str::uuid7(), 'network' => $network]);
    }
    $migration = require database_path('migrations/2026_12_10_160000_track_competitor_consent.php');
    $migration->down();
    $migration->up();
    $this->assertDatabaseMissing('competitors', ['network' => 'youtube']);
    $this->assertDatabaseHas('competitors', ['network' => 'instagram']);
    expect(Schema::hasColumn('competitors', 'single_source_account'))->toBeFalse();
});

test('goal alerts are removed only for metrics of the revoked YouTube account', function () {
    foreach ([['milestone', $this->account->id], ['milestone', null], ['token_expiry', $this->account->id]] as [$kind, $source]) {
        $uuid = (string) Str::uuid7();
        $goal = DB::table('goals')->insertGetId(['uuid' => $uuid, 'user_id' => $this->account->user_id,
            'brand_id' => $this->brand->id, 'social_account_id' => $source, 'kind' => $kind, 'metric' => 'followers',
            'name' => 'Objetivo', 'threshold' => 3, 'last_value' => 25]);
        $this->brand->user->notifications()->create(['id' => (string) Str::uuid7(), 'type' => GoalAlert::class, 'data' => ['goal_id' => $uuid]]);
        DB::table('goal_alert_events')->insert(['user_id' => $this->account->user_id, 'goal_id' => $goal, 'period_key' => '2026-12', 'payload' => '{}']);
        $goals[] = [$goal, $kind === 'milestone' && $source !== null, $uuid];
    }
    Http::fake();
    app(SocialAccountService::class)->disconnect($this->account);
    foreach ($goals as [$goal, $purged, $uuid]) {
        $this->assertDatabaseHas('goals', ['id' => $goal, 'last_value' => $purged ? null : 25]);
        expect($this->brand->user->notifications()->where('data->goal_id', $uuid)->exists())->toBe(! $purged)
            ->and(DB::table('goal_alert_events')->where('goal_id', $goal)->exists())->toBe(! $purged);
    }
});

test('a late poll error cannot overwrite a destination failed by a consent purge', function () {
    $post = Post::factory()->for($this->brand)->create();
    $target = PostTarget::factory()->for($post)->create(['social_account_id' => $this->account->id,
        'network' => 'youtube', 'content_type' => 'youtube_video', 'status' => PostStatus::Processing,
        'external_reference' => 'old-video', 'started_at' => now()]);
    Http::fake(function ($request) {
        if (str_contains($request->url(), '/youtube/v3/videos')) {
            app(SocialAccountService::class)->disconnect($this->account);

            return Http::response(['error' => ['message' => 'late']], 400);
        }

        return Http::response();
    });
    app()->call([new PollPublishStatus($target->id), 'handle']);
    expect($target->fresh()->error_code)->toBe('youtube_consentimiento_retirado');
});

test('renewing access preserves the legacy copy window of a continuous YouTube grant', function () {
    $account = $this->account;
    $account->update(['connected_at' => now()->subDays(10)]);
    $report = Report::factory()->for($this->brand)->create(['user_id' => $account->user_id, 'created_at' => now()->subDay(), 'status' => 'ready']);
    $accounts = app(SocialAccountService::class);
    $accounts->connect($this->brand->user, $this->brand, new ConnectionCandidate(Network::YouTube, 'UC-demo', 'Canal', '@canal', 'new', 'new-r'));
    Http::fake();
    $accounts->disconnect($account);
    $this->assertModelMissing($report);
});

test('legacy copies generated before a historical reauthorization are withdrawn', function () {
    $account = $this->account;
    $account->forceFill(['created_at' => now()->subDays(10), 'connected_at' => now()->subDay()])->save();
    $report = Report::factory()->for($this->brand)->create([
        'user_id' => $account->user_id, 'created_at' => now()->subDays(5), 'status' => 'ready',
    ]);
    $zip = DataExport::withoutUserScope()->create(['user_id' => $account->user_id, 'status' => 'ready']);
    $zip->forceFill(['created_at' => $report->created_at])->save();

    Http::fake();
    app(SocialAccountService::class)->disconnect($account);

    $this->assertModelMissing($report);
    expect($zip->fresh()->status)->toBe(DataExport::STATUS_EXPIRED);
});

test('a disconnect explains cancellation of an export still being assembled', function () {
    $export = DataExport::withoutUserScope()->create(['user_id' => $this->account->user_id, 'status' => 'processing', 'in_progress' => true]);
    $export->forceFill(['source_account_ids' => [$this->account->id]])->save();
    Http::fake();
    app(SocialAccountService::class)->disconnect($this->account);

    expect($export->refresh()->error)->toBeString()->toContain('cuenta');
    Notification::assertSentTo($this->brand->user, AsyncJobFailed::class, fn ($notice) => $notice->reason === $export->error);
});

test('a reconnect request during disconnect does not notify the owner', function (string $caller) {
    $accounts = app(SocialAccountService::class);
    Http::fake(function (Request $request) use ($caller, $accounts) {
        if ($request->url() === 'https://oauth2.googleapis.com/revoke') {
            if ($caller === 'refresh') {
                (new RefreshSocialAccount($this->account->id))->handle(app(ConnectorRegistry::class), $accounts);
            } else {
                $accounts->flagReconnection($this->account, 'Credenciales rechazadas');
            }

            return Http::response();
        }

        return Http::response(['error' => 'invalid_grant'], 400);
    });

    $accounts->disconnect($this->account);
    expect($this->account->fresh()->status)->toBe(SocialAccount::STATUS_DISCONNECTED);
    Notification::assertNotSentTo($this->brand->user, ReconnectRequired::class);
})->with(['refresh', 'publish']);

test('disconnect after invalid grant clears reconnect notices even if the worker delivers late', function (bool $late) {
    Notification::swap(new ChannelManager($this->app));
    Bus::fake([SendQueuedNotifications::class]);
    $accounts = app(SocialAccountService::class);
    Http::fake(['*' => Http::response(['error' => 'invalid_grant'], 400)]);
    (new RefreshSocialAccount($this->account->id))->handle(app(ConnectorRegistry::class), $accounts);
    $job = Bus::dispatched(SendQueuedNotifications::class, fn ($job) => $job->channels === ['database'])->sole();
    $notices = $this->brand->user->notifications()->where('type', ReconnectRequired::class);
    if (! $late) {
        $job->handle(Notification::getFacadeRoot());
        expect($notices->exists())->toBeTrue();
    }

    $accounts->disconnect($this->account->fresh());
    if ($late) {
        $job->handle(Notification::getFacadeRoot());
    }
    expect($notices->exists())->toBeFalse();
})->with([true, false]);

test('withdrawing consent removes a report already rendering before the renderer returns', function () {
    $account = $this->account;
    youtubeSnapshot($account);
    $report = Report::factory()->for($this->brand)->create(['user_id' => $account->user_id, 'format' => 'pdf', 'from' => now()->subDay(), 'to' => now()]);
    $visible = null;
    Http::fake();
    Storage::fake(config('filesystems.media'));
    $this->mock(PdfRenderer::class)->shouldReceive('render')->once()->andReturnUsing(function () use ($account, $report, &$visible) {
        app(SocialAccountService::class)->disconnect($account);
        $visible = $report->fresh() !== null;

        return 'stale PDF';
    });
    app(ReportService::class)->generate($report);
    expect($visible)->toBeFalse();
    $this->assertModelMissing($report);
    Storage::disk(config('filesystems.media'))->assertMissing("reports/{$account->user_id}/{$report->id}.pdf");
});

test('artifact provenance is internal and its schema migration is reversible', function () {
    foreach ([new Report, new DataExport] as $copy) {
        $copy->forceFill(['source_account_ids' => [1, 2]]);
        expect($copy->toArray())->not->toHaveKey('source_account_ids');
    }
    $migration = require database_path('migrations/2026_12_10_170000_track_artifact_source_accounts.php');
    $migration->down();
    foreach (['reports', 'full_exports'] as $table) {
        expect(Schema::hasColumn($table, 'source_account_ids'))->toBeFalse();
    }
    $migration->up();
    foreach (['reports', 'full_exports'] as $table) {
        expect(Schema::hasColumn($table, 'source_account_ids'))->toBeTrue();
    }
});

test('a failed file deletion withdraws the report and retries the disk operation', function () {
    Bus::fake();
    $disk = Storage::fake('local');
    config(['filesystems.media' => 'local']);
    $report = Report::factory()->for($this->brand)->create(['user_id' => $this->account->user_id, 'path' => 'reports/original.pdf', 'status' => 'ready']);
    $disk->put($report->path, 'data');
    $offline = Mockery::mock($disk);
    $offline->shouldReceive('delete')->once()->with($report->path)->andReturn(false);
    Storage::set('local', $offline);
    Http::fake();
    app(SocialAccountService::class)->disconnect($this->account);
    $this->assertModelMissing($report);
    $disk->assertExists($report->path);
    Storage::set('local', $disk);
    Bus::assertDispatched(DeleteWithdrawnArtifact::class, function ($job) {
        expect($job->queue)->toBe(config('queue.map.reports'));
        $job->handle();

        return true;
    });
    $disk->assertMissing($report->path);
});

test('rolling back a local purge preserves both the report and its file for the next attempt', function () {
    $disk = Storage::fake(config('filesystems.media'));
    $report = Report::factory()->for($this->brand)->create(['user_id' => $this->account->user_id, 'path' => 'reports/rollback.csv', 'status' => 'ready']);
    $disk->put($report->path, 'counts');
    expect(fn () => DB::transaction(function () {
        app(YouTubeDataService::class)->purge($this->account, 'disconnect');
        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class, 'rollback');
    $this->assertModelExists($report);
    $disk->assertExists($report->path);
});
