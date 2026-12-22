<?php

use App\Enums\ContentType;
use App\Enums\PostStatus;
use App\Exceptions\PostValidationException;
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
use Tests\Support\McpClient;
use Tests\Support\NewNetworksFake;

uses(McpClient::class);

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

test('un destino con un envío dudoso no se quita ni cambia de tipo', function (string $state, string $change) {
    ($this->publish)();
    match ($state) {
        'fallido' => $this->target->fresh()->forceFill(['status' => PostStatus::Failed, 'error_code' => 'reintentos_agotados'])->save(),
        'editado' => ($this->edit)([($this->pin)()], ['text' => 'Otro texto']),
        'borrador' => app(PostService::class)->unschedule($this->post->user, $this->post->fresh()),
        default => null,
    };
    $media = ($this->media)(2);

    expect(fn () => $change === 'tipo'
        ? ($this->edit)([['content_type' => 'pinterest_carousel'] + ($this->pin)()], ['media' => $media])
        : ($this->edit)([], ['schedule' => false, 'text' => 'Sin destinos']))
        ->toThrow(PostValidationException::class, 'Pinterest (ana_pins)');

    $target = PostTarget::withoutUserScope()->where('post_id', $this->post->id)->sole();
    expect($target->id)->toBe($this->target->id)->and($target->content_type)->toBe(ContentType::PinterestPin)->and($this->post->fresh()->text)->not->toBe('Sin destinos');
})->with(['programado', 'fallido', 'editado', 'borrador'])->with(['tipo', 'quitar']);

test('el aviso dice qué hacer, igual en la web, la API y el MCP', function (bool $failed, string $advice) {
    ($this->publish)();
    if ($failed) {
        $this->target->fresh()->forceFill(['status' => PostStatus::Failed, 'error_code' => 'reintentos_agotados'])->save();
    }
    $user = $this->post->user;
    $key = $this->mcpKey($user);
    $message = 'Pinterest (ana_pins): no se sabe si el envío anterior llegó a publicarse, así que el destino no se puede quitar ni cambiar de tipo. '.$advice;

    $this->actingAs($user)->put(route('posts.update', $this->post), ['text' => 'Hola', 'schedule' => false, 'targets' => []])->assertSessionHasErrors(['targets' => $message]);

    app('auth')->forgetGuards();
    $this->withToken($key)->patchJson('/api/v1/posts/'.$this->post->uuid, ['targets' => [], 'schedule' => false])->assertUnprocessable()->assertJsonPath('errors.targets.0', $message);

    [$isError, $text] = $this->callTool($key, 'update_post', ['post_id' => $this->post->uuid, 'text' => 'Hola', 'targets' => [], 'schedule' => false]);
    expect($isError)->toBeTrue()->and($text)->toContain($message);
})->with([
    'con error' => [true, 'Míralo en la red: si está, pulsa «Ya está publicado»; si no, «Publicar igualmente».'],
    'pendiente de reintento' => [false, 'Se comprobará en la red antes del próximo envío; si no se puede, elige entonces «Ya está publicado» o «Publicar igualmente».'],
]);

test('sin envío dudoso el destino se quita y cambia de tipo como siempre', function (array $attributes) {
    $this->target->forceFill($attributes)->save();
    if (isset($attributes['progress']) && $attributes['status'] === PostStatus::Failed) {
        ($this->edit)([($this->pin)()], ['text' => 'Corregido']); // deja `reconcile`, pero de un envío que la red rechazó
    }

    ($this->edit)([['content_type' => 'pinterest_carousel'] + ($this->pin)()], ['media' => ($this->media)(2)]);

    expect(PostTarget::withoutUserScope()->where('post_id', $this->post->id)->sole()->content_type)->toBe(ContentType::PinterestCarousel);
})->with([
    'sin intentos' => [['status' => PostStatus::Scheduled]],
    'rechazado por la red' => [['status' => PostStatus::Failed, 'attempts' => 1, 'error_code' => 'rechazada', 'progress' => ['pinterest_registrations' => 1]]],
]);
