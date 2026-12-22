<?php

use App\Connectors\ConnectorRegistry;
use App\Connectors\Google\YouTubePublisher;
use App\Connectors\Google\YouTubeQuota;
use App\Connectors\Network;
use App\Enums\ContentType;
use App\Enums\PostStatus;
use App\Jobs\PollPublishStatus;
use App\Jobs\PublishPostTarget;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use App\Services\SocialAccountService;
use App\Support\DailyQuota;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeHttp;

// BE-15: vaciar la caché (un rollback, un cambio de almacén) no puede perder una subida a medias ni el cupo gastado.

const YTD_SESSION = 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&upload_id=DUR1';
const YTD_CHUNK = 256 * 1024;

beforeEach(function () {
    Cache::flush();
    Queue::fake();
    Notification::fake();
    Storage::fake('local');
    config(['filesystems.media' => 'local', 'social.youtube.chunk_bytes' => YTD_CHUNK, 'social.youtube.daily_quota' => 10000, 'social.youtube.upload_cost' => 1600, 'social.youtube.upload_budget_seconds' => 0]);
    $this->http = new FakeHttp;
    $this->app->instance(ConnectorRegistry::class, (new ConnectorRegistry)->registerPublisher(Network::YouTube, new YouTubePublisher));

    $this->account = SocialAccount::factory()->create(['network' => Network::YouTube, 'external_id' => 'UCabcdefghij0123456789', 'access_token' => 'yt-access-token']);
    $asset = MediaAsset::factory()->video(duration: 45)->create(['user_id' => $this->account->user_id, 'size' => 2 * YTD_CHUNK]);
    Storage::disk('local')->put($asset->path, str_repeat('v', 2 * YTD_CHUNK));
    $post = Post::factory()->create(['brand_id' => $this->account->brand_id, 'user_id' => $this->account->user_id, 'text' => 'Título', 'scheduled_at' => now()->subMinute(), 'status' => PostStatus::Scheduled]);
    $post->media()->attach($asset->id, ['position' => 0]);
    $this->target = PostTarget::factory()->create([
        'post_id' => $post->id, 'user_id' => $this->account->user_id, 'social_account_id' => $this->account->id, 'network' => Network::YouTube, 'content_type' => ContentType::YouTubeVideo,
    ]);
    $this->http->on('POST', '#uploadType=resumable#', ['status' => 200, 'headers' => ['Location' => YTD_SESSION]]);
    $this->half = ['status' => 308, 'headers' => ['Range' => 'bytes=0-'.(YTD_CHUNK - 1)]];
    $this->job = function (string $class): PostTarget {
        app()->call([new $class($this->target->id), 'handle']);

        return $this->target->fresh();
    };
});

test('vaciar la caché a mitad de la subida no la pierde', function () {
    $this->http->on('PUT', '#upload_id=DUR1$#', FakeHttp::seq($this->half, $this->half, ['status' => 200, 'json' => ['id' => 'VID1']]));

    expect(($this->job)(PublishPostTarget::class)->external_reference)->toBe('subiendo');
    Cache::flush();
    $target = ($this->job)(PollPublishStatus::class);

    expect($target->status)->toBe(PostStatus::Processing)->and($target->external_reference)->toBe('VID1')
        ->and($target->progress)->toBeNull() // la dirección de subida ya no hace falta
        ->and($this->http->callsTo('POST', '#uploadType=resumable#'))->toHaveCount(1)
        ->and((new YouTubeQuota)->used())->toBe(1600);
});

test('un reintento tras un corte sigue la misma subida aunque se haya vaciado la caché', function () {
    $this->http->on('PUT', '#upload_id=DUR1$#', FakeHttp::seq(
        ['status' => 503], ['status' => 503], // el trozo y la consulta de lo recibido
        $this->half, ['status' => 200, 'json' => ['id' => 'VID1']],
    ))->on('GET', '#playlistItems#', ['json' => ['items' => []]]);

    $target = ($this->job)(PublishPostTarget::class);
    expect($target->status)->toBe(PostStatus::Scheduled);

    Cache::flush();
    $this->travelTo($target->next_attempt_at->copy()->addSecond());

    expect(($this->job)(PublishPostTarget::class)->external_reference)->toBe('VID1')
        ->and($this->http->callsTo('POST', '#uploadType=resumable#'))->toHaveCount(1);
});

test('si la sesión caducó antes del reintento se abre otra', function () {
    $this->http->on('PUT', '#upload_id=DUR1$#', FakeHttp::seq(['status' => 503], ['status' => 503], ['status' => 410], ['status' => 410], $this->half))
        ->on('GET', '#playlistItems#', ['json' => ['items' => []]]);

    $target = ($this->job)(PublishPostTarget::class);
    $this->travelTo($target->next_attempt_at->copy()->addSecond());
    $target = ($this->job)(PublishPostTarget::class);

    expect($target->status)->toBe(PostStatus::Processing)->and($this->http->callsTo('POST', '#uploadType=resumable#'))->toHaveCount(2);
});

test('desconectar el canal borra la dirección de subida guardada', function () {
    $this->http->on('PUT', '#upload_id=DUR1$#', $this->half)->on('POST', '#oauth2.googleapis.com/revoke#', ['status' => 200]);
    expect(json_encode(($this->job)(PublishPostTarget::class)->progress))->toContain('DUR1');

    app(SocialAccountService::class)->disconnect($this->account->fresh());

    expect((string) json_encode($this->target->fresh()->progress))->not->toContain('DUR1');
});

test('el cupo gastado de YouTube sobrevive a vaciar la caché', function () {
    $quota = new YouTubeQuota;
    $quota->charge(1600);
    $quota->charge(50);
    Cache::flush();
    expect($quota->used())->toBe(1650);

    $quota->markExhausted();
    Cache::flush();
    expect($quota->used())->toBe(10000);

    $this->travel(2)->days();
    expect($quota->used())->toBe(0)->and(DailyQuota::prune())->toBe(0);
    $this->travel(8)->days();
    expect(DailyQuota::prune())->toBe(1);
});
