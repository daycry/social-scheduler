<?php

use App\Enums\ContentType;
use App\Enums\PostStatus;
use App\Jobs\PublishPostTarget;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostTarget;
use App\Services\PostService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Support\NewNetworksFake;

// Tercera revisión, puntos 2 y 3: editar un destino cuyo envío se quedó sin respuesta no hace perder la comprobación.

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    Queue::fake();
    $this->freezeSecond();
    $this->account = NewNetworksFake::pinterestAccount(['meta' => ['boards' => [['id' => '549755885175', 'name' => 'Recetas'], ['id' => '222', 'name' => 'Otro']]]]);
    $this->post = Post::factory()->create(['brand_id' => $this->account->brand_id, 'user_id' => $this->account->user_id, 'text' => 'Hola', 'scheduled_at' => now()->subMinutes(5), 'status' => PostStatus::Scheduled]);
    $this->media = fn (int $n) => MediaAsset::factory()->count($n)->create(['kind' => 'image', 'mime' => 'image/jpeg', 'user_id' => $this->account->user_id])->pluck('id')->all();
    $this->post->media()->attach(($this->media)(1)[0], ['position' => 0]);
    $this->target = PostTarget::factory()->create([
        'post_id' => $this->post->id, 'user_id' => $this->post->user_id, 'social_account_id' => $this->account->id, 'network' => 'pinterest', 'content_type' => ContentType::PinterestPin,
        'options' => ['pinterest_board_id' => '549755885175', 'pinterest_title' => 'Título'], 'status' => PostStatus::Scheduled,
    ]);
    $this->publish = function (): PostTarget {
        app()->call([new PublishPostTarget($this->target->id), 'handle']);

        return $this->target->fresh();
    };
    // El primer pin se crea, pero su respuesta se pierde.
    $this->created = 0;
    Http::fake(['api.pinterest.com/v5/pins*' => fn (Request $r) => match (true) {
        $r->method() === 'GET' => Http::response(['items' => [['id' => '9004', 'board_id' => '549755885175', 'title' => 'Título', 'description' => 'Hola', 'created_at' => now()->toIso8601String()]]]),
        ++$this->created === 1 => throw new ConnectionException('timeout'),
        default => Http::response(['id' => '9999'], 201),
    }]);
    /** @param  list<array<string, mixed>>  $targets */
    $this->edit = fn (array $targets, array $changes = []): Post => app(PostService::class)->update($this->post->user, $this->post->fresh(), $changes + [
        'text' => 'Hola', 'schedule' => true, 'scheduled_at' => now()->addMinutes(5), 'media' => $this->post->media()->pluck('media_assets.id')->all(), 'targets' => $targets,
    ]);
    $this->pin = fn (array $options = []): array => ['account_id' => $this->account->id, 'content_type' => 'pinterest_pin', 'options' => $options + $this->target->options];
});

test('tras un envío dudoso se busca con el tablero y el título que se enviaron', function (array $options) {
    ($this->publish)();
    ($this->edit)([($this->pin)($options)]);
    $this->travel(6)->minutes();

    $target = ($this->publish)();

    expect($target->external_id)->toBe('9004')->and($target->status_note)->toContain('La edición no se aplicó')->and($this->created)->toBe(1);
})->with([
    'otro tablero' => [['pinterest_board_id' => '222']],
    'otro título' => [['pinterest_title' => 'Nuevo']],
    'sin título' => [['pinterest_title' => null]],
]);
