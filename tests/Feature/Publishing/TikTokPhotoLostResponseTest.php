<?php

use App\Enums\ContentType;
use App\Enums\PostStatus;
use App\Jobs\PublishPostTarget;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\PostService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

// Tercera revisión, sospecha confirmada: TikTok crea la publicación de fotos en `content/init` y sin el `publish_id` de su respuesta no hay
// forma de consultarla. Repetir la llamada publicaba dos veces.

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    Queue::fake();
    config(['social.tiktok.verified_domain' => 'https://media.midominio.test']);
    $user = User::factory()->create();
    $account = SocialAccount::factory()->for($user)->create(['brand_id' => Brand::factory()->for($user)->create()->id, 'network' => 'tiktok', 'external_id' => 'OPEN1']);
    $this->post = Post::factory()->create(['brand_id' => $account->brand_id, 'user_id' => $user->id, 'text' => 'Hola', 'scheduled_at' => now()->subMinute(), 'status' => PostStatus::Scheduled]);
    $this->post->media()->attach(MediaAsset::factory()->create(['kind' => 'image', 'mime' => 'image/jpeg', 'user_id' => $user->id])->id, ['position' => 0]);
    $this->target = PostTarget::factory()->create(['post_id' => $this->post->id, 'user_id' => $user->id, 'social_account_id' => $account->id, 'network' => 'tiktok', 'content_type' => ContentType::TikTokPhoto, 'status' => PostStatus::Scheduled]);
    /** @param  list<Closure>  $responses  Una por llamada a `content/init`. */
    $this->tiktok = function (array $responses): void {
        $this->calls = 0;
        Http::fake(['*/v2/post/publish/content/init/' => function () use ($responses) {
            return $responses[$this->calls++]();
        }]);
    };
    $this->ok = fn () => Http::response(['data' => ['publish_id' => 'ph1'], 'error' => ['code' => 'ok', 'message' => '']]);
    $this->publish = function (): PostTarget {
        app()->call([new PublishPostTarget($this->target->id), 'handle']);

        return $this->target->fresh();
    };
});

test('unas fotos cuya respuesta se perdió no se envían otra vez: decide el usuario', function (bool $edited) {
    ($this->tiktok)([fn () => throw new ConnectionException('timeout'), $this->ok]);
    $target = ($this->publish)();
    expect($target->status)->toBe(PostStatus::Scheduled)->and($target->delivery_uncertain)->toBeTrue();
    if ($edited) {
        app(PostService::class)->update($this->post->user, $this->post->fresh(), [
            'text' => 'Otro texto', 'schedule' => true, 'scheduled_at' => now()->addMinute(), 'media' => $this->post->media()->pluck('media_assets.id')->all(),
            'targets' => [['account_id' => $target->social_account_id, 'content_type' => 'tiktok_photo']],
        ]);
    }
    $this->travel(5)->minutes();

    $target = ($this->publish)();

    expect($this->calls)->toBe(1)->and($target->status)->toBe(PostStatus::Failed)->and($target->error_code)->toBe('no_verificable')->and($target->mayBePublished())->toBeTrue();

    app(PostService::class)->retryFailed($this->post->user, $this->post->fresh(), $target, force: true);
    expect(($this->publish)()->external_reference)->toBe('ph1')->and($this->calls)->toBe(2);
})->with(['tal cual' => false, 'editadas' => true]);

test('unas fotos que TikTok rechazó por ritmo se reintentan sin más', function () {
    ($this->tiktok)([fn () => Http::response(['error' => ['code' => 'rate_limit_exceeded', 'message' => '']], 429), $this->ok]);
    ($this->publish)();
    $this->travel(5)->minutes();

    $target = ($this->publish)();

    expect($target->status)->toBe(PostStatus::Processing)->and($target->external_reference)->toBe('ph1')->and($target->progress)->toBe([])->and($this->calls)->toBe(2);
});
