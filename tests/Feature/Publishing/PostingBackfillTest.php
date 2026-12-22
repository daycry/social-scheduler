<?php

use App\Enums\ContentType;
use App\Enums\PostStatus;
use App\Jobs\PollPublishStatus;
use App\Jobs\PublishPostTarget;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\PublishAttempt;
use App\Services\Posts\PostScheduling;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Support\NewNetworksFake;

// Tercera revisión, punto 1: Pinterest y las fotos de TikTok no anotaban `posting`. La migración lo añade a los envíos que ya estaban a medias al desplegar.

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    Queue::fake();
    $this->account = NewNetworksFake::pinterestAccount();

    /** Destino tal y como lo dejaba la versión anterior: con el intento registrado, pero sin `posting`. */
    $this->legacy = function (array $attributes, ContentType $type = ContentType::PinterestPin, ?string $outcome = 'transitorio', ?string $error = 'pinterest_no_disponible'): PostTarget {
        $post = Post::factory()->create(['brand_id' => $this->account->brand_id, 'user_id' => $this->account->user_id, 'text' => 'Hola', 'scheduled_at' => now()->subMinutes(5), 'status' => PostStatus::Scheduled]);
        $kind = $type === ContentType::PinterestVideo ? ['kind' => 'video', 'mime' => 'video/mp4'] : ['kind' => 'image', 'mime' => 'image/jpeg'];
        foreach (range(0, $type === ContentType::PinterestCarousel ? 1 : 0) as $position) {
            $post->media()->attach(MediaAsset::factory()->create($kind + ['user_id' => $this->account->user_id])->id, ['position' => $position]);
        }
        $target = PostTarget::factory()->create($attributes + [
            'post_id' => $post->id, 'user_id' => $post->user_id, 'social_account_id' => $this->account->id, 'network' => 'pinterest', 'content_type' => $type,
            'options' => ['pinterest_board_id' => '549755885175'], 'status' => PostStatus::Scheduled, 'attempts' => 1,
        ]);
        if ($outcome !== null) {
            (new PublishAttempt)->forceFill(['post_target_id' => $target->id, 'user_id' => $post->user_id, 'attempt_no' => 1, 'outcome' => $outcome, 'error_code' => $error, 'started_at' => now()->subMinutes(4)])->save();
        }

        return $target;
    };
    $this->migrate = fn () => (require database_path('migrations/2026_12_21_100000_add_delivery_uncertain_to_post_targets.php'))->up();
    $this->run1 = function (PostTarget $target, string $job): PostTarget {
        app()->call([new $job($target->id), 'handle']);

        return $target->fresh();
    };
    $this->pinCreado = fn () => Http::fake([
        'api.pinterest.com/v5/media/8001' => Http::response(['status' => 'succeeded']),
        'api.pinterest.com/v5/pins*' => fn (Request $r) => $r->method() === 'POST' ? Http::response(['id' => '9999'], 201) : Http::response(['items' => [
            ['id' => '9004', 'board_id' => '549755885175', 'title' => 'Hola', 'description' => 'Hola', 'created_at' => now()->subMinutes(3)->toIso8601String()],
        ]]),
    ]);
});

test('un pin enviado antes del despliegue se busca en vez de repetirse', function (array $attributes, ContentType $type, string $job) {
    $target = ($this->legacy)($attributes + ['started_at' => now()->subMinutes(11)], $type, $type === ContentType::PinterestVideo ? 'procesando' : 'transitorio', null);
    ($this->migrate)();
    ($this->pinCreado)();
    if ($target->status === PostStatus::Failed) {
        app(PostScheduling::class)->retryFailed($target->post);
    }

    expect(($this->run1)($target, $job)->external_id)->toBe('9004');
    Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
})->with([
    'programado tras un 5xx' => [['status' => PostStatus::Scheduled], ContentType::PinterestPin, PublishPostTarget::class],
    'carrusel programado' => [['status' => PostStatus::Scheduled], ContentType::PinterestCarousel, PublishPostTarget::class],
    'colgado publicando' => [['status' => PostStatus::Publishing], ContentType::PinterestPin, PublishPostTarget::class],
    'fallido y reintentado' => [['status' => PostStatus::Failed, 'attempts' => 4, 'error_code' => 'reintentos_agotados'], ContentType::PinterestPin, PublishPostTarget::class],
    'editado tras el fallo' => [['progress' => ['reconcile' => ['text' => 'Hola', 'pending' => true]], 'attempts' => 0], ContentType::PinterestPin, PublishPostTarget::class],
    'vídeo procesando' => [['status' => PostStatus::Processing, 'external_reference' => '8001'], ContentType::PinterestVideo, PollPublishStatus::class],
]);

test('un vídeo fallido tras la subida queda marcado y también lo que guardó un borrador para comprobar', function () {
    $failed = ($this->legacy)(['status' => PostStatus::Failed, 'external_reference' => '8001', 'error_code' => 'timeout_procesado'], ContentType::PinterestVideo, 'procesando', null);
    $draft = ($this->legacy)(['status' => PostStatus::Draft, 'attempts' => 0, 'progress' => ['reconcile' => ['reference' => '8001', 'progress' => ['pinterest_registrations' => 1], 'pending' => true]]]);
    ($this->migrate)();

    expect($failed->fresh()->progress)->toBe(['posting' => true])
        ->and($draft->fresh()->progress)->toEqual(['reconcile' => ['reference' => '8001', 'progress' => ['pinterest_registrations' => 1, 'posting' => true], 'pending' => true]]);
});

test('la migración no marca lo que no se envió ni otras redes, y se puede repetir', function () {
    $untouched = [
        ($this->legacy)(['attempts' => 0], outcome: null),
        ($this->legacy)([], error: 'rate_limit'),
        ($this->legacy)(['status' => PostStatus::Published]),
        ($this->legacy)(['external_reference' => '8001', 'progress' => ['pinterest_upload' => ['url' => 'https://x'], 'pinterest_registrations' => 1]], ContentType::PinterestVideo),
        ($this->legacy)(['status' => PostStatus::Failed, 'external_reference' => '8001', 'progress' => ['pinterest_registrations' => 2], 'error_code' => 'subida_rechazada'], ContentType::PinterestVideo),
        ($this->legacy)(['status' => PostStatus::Failed, 'external_reference' => '8001', 'error_code' => 'video_fallido'], ContentType::PinterestVideo, 'procesando', null),
        ($this->legacy)(['network' => 'linkedin', 'content_type' => ContentType::LinkedInImage, 'progress' => ['assets' => ['urn:li:image:I1']]]),
    ];
    $sent = ($this->legacy)(['progress' => ['otro' => 1]]);
    $before = array_map(fn (PostTarget $t) => $t->fresh()->progress, $untouched);

    ($this->migrate)();
    ($this->migrate)();

    expect(array_map(fn (PostTarget $t) => $t->fresh()->progress, $untouched))->toBe($before)
        ->and($sent->fresh()->progress)->toEqual(['otro' => 1, 'posting' => true]);
});

test('unas fotos de TikTok enviadas antes del despliegue tampoco se repiten; un vídeo sí puede seguir', function () {
    $photo = ($this->legacy)(['network' => 'tiktok', 'content_type' => ContentType::TikTokPhoto, 'options' => []]);
    $video = ($this->legacy)(['network' => 'tiktok', 'content_type' => ContentType::TikTokVideo, 'options' => []]);
    ($this->migrate)();

    expect($photo->fresh()->progress)->toBe(['posting' => true])->and($video->fresh()->progress)->toBeNull();
});
