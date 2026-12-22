<?php

use App\Connectors\ConnectorRegistry;
use App\Connectors\Meta\Facebook\FacebookPublisher;
use App\Connectors\Network;
use App\Enums\PostStatus;
use App\Jobs\DispatchDuePosts;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Posts\PostScheduling;
use App\Services\PostService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Support\FakeGraph;

// Auditoria del 2026-12-21 (N-BE-01, N-BE-03 y N-BE-05): un envio del que no se sabe si llego a Facebook nunca se repite sin comprobarlo.

const SD_PAGE = '1065269806670778';

beforeEach(function () {
    Carbon::setTestNow('2026-11-01 13:01:00');
    Notification::fake();
    Http::preventStrayRequests();
    config(['social.meta.graph_version' => 'v23.0']);
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->account = SocialAccount::factory()->for($this->user)->create([
        'brand_id' => $this->brand->id, 'network' => Network::Facebook, 'external_id' => SD_PAGE, 'access_token' => 'page-token-xyz',
    ]);
    $this->graph = new FakeGraph;
    $this->app->instance(ConnectorRegistry::class, (new ConnectorRegistry)->registerPublisher(Network::Facebook, new FacebookPublisher));
});

function sdTarget(string $type, ?string $text, ?MediaAsset $media = null): PostTarget
{
    $post = Post::factory()->create(['brand_id' => test()->brand->id, 'user_id' => test()->user->id, 'text' => $text, 'scheduled_at' => now()->subMinute(), 'status' => PostStatus::Scheduled]);
    if ($media !== null) {
        $post->media()->attach($media->id, ['position' => 0]);
    }

    return PostTarget::factory()->create(['post_id' => $post->id, 'user_id' => test()->user->id, 'social_account_id' => test()->account->id, 'network' => Network::Facebook, 'content_type' => $type]);
}

function sdTick(string $at): void
{
    Carbon::setTestNow($at);
    app(DispatchDuePosts::class)();
}

/** @return array<string, mixed> */
function sdPosted(string $message): array
{
    return ['data' => [['id' => SD_PAGE.'_901', 'message' => $message, 'permalink_url' => 'https://www.facebook.com/x', 'created_time' => '2026-11-01T13:01:30+0000']]];
}

test('Facebook: si la comprobación del reintento falla no se publica otra vez y se resuelve al poder comprobar (N-BE-01)', function (string $type, string $edge, string $field) {
    $media = $type === 'facebook_text' ? null : MediaAsset::factory()->video()->for($this->user)->create();
    $create = $type === 'facebook_text' ? 'feed' : 'videos';
    $this->graph->on('POST', '#^'.SD_PAGE.'/'.$create.'$#', new ConnectionException('timeout'))
        ->on('GET', '#^'.SD_PAGE.'/'.$edge.'$#', FakeGraph::seq(new ConnectionException('timeout'), ['data' => [['id' => SD_PAGE.'_901', $field => 'Hola', 'created_time' => '2026-11-01T13:01:30+0000']]]));
    $target = sdTarget($type, 'Hola', $media);

    sdTick('2026-11-01 13:01:00');
    sdTick('2026-11-01 14:00:00');

    expect($target->fresh()->status)->toBe(PostStatus::Scheduled)
        ->and($this->graph->callsTo('POST', '#/'.$create.'$#'))->toHaveCount(1);

    sdTick('2026-11-01 15:00:00');

    expect($target->fresh()->status)->toBe(PostStatus::Published)->and($target->fresh()->external_id)->toBe(SD_PAGE.'_901')
        ->and($this->graph->callsTo('POST', '#/'.$create.'$#'))->toHaveCount(1);
})->with([
    'texto' => ['facebook_text', 'posts', 'message'],
    'vídeo' => ['facebook_video', 'videos', 'description'],
]);

test('Facebook: «Reintentar» tras un envío dudoso y un error posterior comprueba la red antes de publicar (N-BE-03)', function () {
    $this->graph->on('POST', '#^'.SD_PAGE.'/feed$#', new ConnectionException('timeout'))
        ->on('GET', '#^'.SD_PAGE.'/posts$#', sdPosted('Hola'));
    $target = sdTarget('facebook_text', 'Hola');
    sdTick('2026-11-01 13:01:00');
    expect($target->fresh()->error_code)->toBe('red');

    // La cuenta queda por reconectar mas de 24 h: el destino pasa a `vencida`, que por si solo no dice nada del envio anterior.
    $this->account->forceFill(['status' => SocialAccount::STATUS_RECONNECT])->save();
    sdTick('2026-11-02 14:00:00');
    expect($target->fresh()->status)->toBe(PostStatus::Failed)->and($target->fresh()->error_code)->toBe('vencida');

    $this->account->forceFill(['status' => SocialAccount::STATUS_ACTIVE])->save();
    app(PostScheduling::class)->retryFailed($target->post->fresh());

    expect($target->fresh()->status)->toBe(PostStatus::Published)->and($target->fresh()->external_id)->toBe(SD_PAGE.'_901')
        ->and($this->graph->callsTo('POST', '#/feed$#'))->toHaveCount(1);
});

test('Facebook: un rechazo claro no deja duda y «Reintentar» publica sin comprobar (N-BE-03)', function () {
    $this->graph->on('POST', '#^'.SD_PAGE.'/feed$#', FakeGraph::seq(FakeGraph::error(100, 'Invalid parameter'), ['id' => SD_PAGE.'_902']));
    $target = sdTarget('facebook_text', 'Hola');
    sdTick('2026-11-01 13:01:00');
    expect($target->fresh()->error_code)->toBe('rechazada')->and($target->fresh()->delivery_uncertain)->toBeFalse();

    app(PostScheduling::class)->retryFailed($target->post->fresh());

    expect($target->fresh()->external_id)->toBe(SD_PAGE.'_902')->and($this->graph->callsTo('GET', '#.*#'))->toBe([]);
});

test('Facebook: un reel sin texto cuya fase final se pierde no se sube otra vez (N-BE-05)', function (array $status, PostStatus $expected, int $finishes) {
    $starts = fn () => array_filter($this->graph->callsTo('POST', '#/video_reels$#'), fn ($c) => $c['params']['upload_phase'] === 'start');
    $ends = fn () => array_filter($this->graph->callsTo('POST', '#/video_reels$#'), fn ($c) => $c['params']['upload_phase'] === 'finish');
    $this->graph->on('POST', '#^'.SD_PAGE.'/video_reels$#', FakeGraph::seq(['video_id' => 'V1', 'upload_url' => 'https://rupload.facebook.com/video-upload/v23.0/V1'], new ConnectionException('timeout'), ['success' => true]))
        ->on('POST', '#video-upload#', ['success' => true])
        ->on('GET', '#^V1$#', $status);
    $target = sdTarget('facebook_reel', null, MediaAsset::factory()->video()->for($this->user)->create());

    sdTick('2026-11-01 13:01:00');
    expect($target->fresh()->status)->toBe(PostStatus::Scheduled)->and($target->fresh()->progress)->toBe(['video_id' => 'V1']);
    sdTick('2026-11-01 14:00:00');

    expect($target->fresh()->status)->toBe($expected)->and($starts())->toHaveCount(1)->and($ends())->toHaveCount($finishes)
        ->and($target->fresh()->external_id ?? $target->fresh()->external_reference)->toBe('V1');
})->with([
    'ya publicado' => [['status' => ['video_status' => 'ready']], PostStatus::Published, 1],
    'procesado pero sin publicar: se cierra el mismo vídeo' => [['status' => ['video_status' => 'ready', 'processing_phase' => ['status' => 'complete'], 'publishing_phase' => ['status' => 'not_started']]], PostStatus::Processing, 2],
    'publicado según la guía de Reels («completed»)' => [['status' => ['video_status' => 'processing', 'publishing_phase' => ['status' => 'completed']]], PostStatus::Published, 1],
    'aceptado y procesándose' => [['status' => ['video_status' => 'processing', 'processing_phase' => ['status' => 'in_progress']]], PostStatus::Processing, 1],
    'subido pero sin cerrar: se cierra el mismo vídeo' => [['status' => ['video_status' => 'upload_complete', 'processing_phase' => ['status' => 'not_started'], 'publishing_phase' => ['status' => 'not_started']]], PostStatus::Processing, 2],
]);

test('Facebook: un vídeo sin texto se reconoce por su duración; si aún no se sabe, no se repite (N-BE-05)', function (array $video, PostStatus $expected, int $posts) {
    $this->graph->on('POST', '#^'.SD_PAGE.'/videos$#', FakeGraph::seq(new ConnectionException('timeout'), ['id' => 'V2']))
        ->on('GET', '#^'.SD_PAGE.'/videos$#', ['data' => [$video + ['id' => 'V1', 'created_time' => '2026-11-01T13:01:30+0000']]])
        ->on('GET', '#^V2$#', ['status' => ['video_status' => 'processing']]);
    $target = sdTarget('facebook_video', null, MediaAsset::factory()->video(duration: 45)->for($this->user)->create());

    sdTick('2026-11-01 13:01:00');
    sdTick('2026-11-01 14:00:00');

    expect($target->fresh()->status)->toBe($expected)->and($this->graph->callsTo('POST', '#/videos$#'))->toHaveCount($posts);
})->with([
    'misma duración' => [['length' => 45.02], PostStatus::Published, 1],
    'duración aún desconocida' => [[], PostStatus::Scheduled, 1],
    'otro vídeo' => [['length' => 12.0], PostStatus::Processing, 2],
    'vídeo ajeno con texto' => [['length' => 45.0, 'description' => 'Otro'], PostStatus::Processing, 2],
]);

/** Edita la publicación del destino antes de que se reintente. */
function sdEdit(PostTarget $target, array $changes): void
{
    app(PostService::class)->update(test()->user, $target->post->fresh(), $changes + [
        'text' => $target->post->text, 'scheduled_at' => now()->addMinutes(5), 'schedule' => true, 'media' => $target->post->media->pluck('id')->all(),
        'targets' => [['account_id' => test()->account->id, 'content_type' => $target->content_type->value]],
    ]);
}

test('Facebook: poner texto o cambiar el vídeo antes del reintento no repite el vídeo sin texto que ya salió', function (Closure $changes) {
    $this->graph->on('POST', '#^'.SD_PAGE.'/videos$#', FakeGraph::seq(new ConnectionException('timeout'), ['id' => 'V2']))
        ->on('GET', '#^'.SD_PAGE.'/videos$#', ['data' => [['id' => 'V1', 'length' => 45.02, 'created_time' => '2026-11-01T13:01:30+0000']]])
        ->on('GET', '#^V2$#', ['status' => ['video_status' => 'processing']]);
    $target = sdTarget('facebook_video', null, MediaAsset::factory()->video(duration: 45)->for($this->user)->create());
    sdTick('2026-11-01 13:01:00');

    sdEdit($target, $changes->call($this));
    sdTick('2026-11-01 14:00:00');

    expect($target->fresh()->external_id)->toBe('V1')->and($target->fresh()->status_note)->toContain('La edición no se aplicó')
        ->and($this->graph->callsTo('POST', '#/videos$#'))->toHaveCount(1);
})->with([
    'texto añadido' => [fn () => ['text' => 'Ahora con texto']],
    'otro vídeo' => [fn () => ['media' => [MediaAsset::factory()->video(duration: 12)->for($this->user)->create()->id]]],
]);

test('Facebook: quitar el texto antes del reintento no repite lo que ya salió con él', function () {
    $this->graph->on('POST', '#^'.SD_PAGE.'/videos$#', FakeGraph::seq(new ConnectionException('timeout'), ['id' => 'V2']))
        ->on('GET', '#^'.SD_PAGE.'/videos$#', ['data' => [['id' => 'V1', 'description' => 'Hola', 'length' => 45.0, 'created_time' => '2026-11-01T13:01:30+0000']]]);
    $target = sdTarget('facebook_video', 'Hola', MediaAsset::factory()->video(duration: 45)->for($this->user)->create());
    sdTick('2026-11-01 13:01:00');

    sdEdit($target, ['text' => null]);
    sdTick('2026-11-01 14:00:00');

    expect($target->fresh()->external_id)->toBe('V1');
});
