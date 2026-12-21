<?php

use App\Connectors\ConnectorRegistry;
use App\Connectors\Data\PublishResult;
use App\Connectors\Exceptions\PermanentPublishException;
use App\Connectors\Exceptions\TransientPublishException;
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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Support\FakeGraph;
use Tests\Support\FakePublisher;
use Tests\Support\McpClient;

// Revisión, punto 3: si la red no deja comprobar un envío dudoso, el destino falla con la causa y el usuario decide; nunca se publica a ciegas.

uses(McpClient::class);

const UD_PAGE = '1065269806670778';

beforeEach(function () {
    Carbon::setTestNow('2026-11-01 13:01:00');
    Notification::fake();
    Http::preventStrayRequests();
    config(['social.meta.graph_version' => 'v23.0']);
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->account = SocialAccount::factory()->for($this->user)->create([
        'brand_id' => $this->brand->id, 'network' => Network::Facebook, 'external_id' => UD_PAGE, 'access_token' => 'page-token-xyz',
    ]);
    $this->graph = new FakeGraph;
    $this->app->instance(ConnectorRegistry::class, (new ConnectorRegistry)->registerPublisher(Network::Facebook, new FacebookPublisher));
});

function udTarget(string $type = 'facebook_text', ?string $text = 'Hola', ?MediaAsset $media = null, array $attrs = []): PostTarget
{
    $post = Post::factory()->create(['brand_id' => test()->brand->id, 'user_id' => test()->user->id, 'text' => $text, 'scheduled_at' => now()->subMinute(), 'status' => PostStatus::Scheduled]);
    if ($media !== null) {
        $post->media()->attach($media->id, ['position' => 0]);
    }

    return PostTarget::factory()->create($attrs + ['post_id' => $post->id, 'user_id' => test()->user->id, 'social_account_id' => test()->account->id, 'network' => Network::Facebook, 'content_type' => $type]);
}

function udTick(string $at): void
{
    Carbon::setTestNow($at);
    app(DispatchDuePosts::class)();
}

/** Destino fallido porque la página no deja leer lo publicado tras un envío sin respuesta. */
function udFailed(array $attrs = [], ?array $later = null): PostTarget
{
    $refused = FakeGraph::error(10, 'Requires pages_read_engagement');
    test()->graph->on('POST', '#^'.UD_PAGE.'/feed$#', FakeGraph::seq(new ConnectionException('timeout'), ['id' => UD_PAGE.'_902']))
        ->on('GET', '#^'.UD_PAGE.'/posts$#', $later === null ? $refused : FakeGraph::seq($refused, $refused, $later));
    $target = udTarget(attrs: $attrs);
    udTick('2026-11-01 13:01:00');
    udTick('2026-11-01 14:00:00');

    return $target->fresh();
}

test('Facebook: un rechazo permanente al comprobar falla con la causa y no publica otra vez', function () {
    $target = udFailed();

    expect($target->status)->toBe(PostStatus::Failed)->and($target->error_code)->toBe('no_verificable')
        ->and($target->error_message)->toContain('pages_read_engagement')->toContain('«Ya está publicado»')->toContain('«Publicar igualmente»')
        ->and($this->graph->callsTo('POST', '#/feed$#'))->toHaveCount(1);
});

test('Facebook: la historia y el vídeo ya subido tampoco se repiten si su consulta se rechaza', function (string $type, ?MediaAsset $media, string $edge, array $progress) {
    $this->graph->on('GET', '#.*#', FakeGraph::error(10, 'Requires pages_read_engagement'));
    $target = udTarget($type, null, $media, ['attempts' => 1, 'delivery_uncertain' => true, 'progress' => $progress]);

    udTick('2026-11-01 14:00:00');

    expect($target->fresh()->error_code)->toBe('no_verificable')->and($this->graph->callsTo('POST', $edge))->toBe([]);
})->with([
    'historia de foto' => ['facebook_story', fn () => MediaAsset::factory()->for($this->user)->create(), '#stories#', fn () => ['photos' => [(string) MediaAsset::query()->withoutGlobalScopes()->max('id') => ['id' => 'F1', 'at' => now()->timestamp]]]],
    'reel' => ['facebook_reel', fn () => MediaAsset::factory()->video()->for($this->user)->create(), '#video_reels#', ['video_id' => 'V1']],
]);

test('Facebook: un vídeo sin texto cuyo archivo no tiene duración guardada pide decidir en vez de esperar siempre', function () {
    $this->graph->on('POST', '#^'.UD_PAGE.'/videos$#', new ConnectionException('timeout'))
        ->on('GET', '#^'.UD_PAGE.'/videos$#', ['data' => [['id' => 'V1', 'length' => 45.0, 'created_time' => '2026-11-01T13:01:30+0000']]]);
    $target = udTarget('facebook_video', null, tap(MediaAsset::factory()->video()->for($this->user)->create())->update(['duration' => null]));
    udTick('2026-11-01 13:01:00');
    udTick('2026-11-01 14:00:00');

    expect($target->fresh()->error_code)->toBe('no_verificable')->and($this->graph->callsTo('POST', '#/videos$#'))->toHaveCount(1);
});

test('si antes no salió nada, no poder comprobar no impide publicar', function () {
    $this->graph->on('POST', '#^'.UD_PAGE.'/feed$#', FakeGraph::seq(FakeGraph::error(32, 'Page request limit reached'), ['id' => UD_PAGE.'_902']))
        ->on('GET', '#^'.UD_PAGE.'/posts$#', FakeGraph::error(10, 'Requires pages_read_engagement'));
    $target = udTarget();
    udTick('2026-11-01 13:01:00');
    expect($target->fresh()->delivery_uncertain)->toBeFalse();
    udTick('2026-11-01 15:00:00');

    expect($target->fresh()->status)->toBe(PostStatus::Published);
});

test('«Reintentar» vuelve a comprobar y tampoco publica a ciegas', function () {
    $target = udFailed(later: ['data' => [['id' => UD_PAGE.'_901', 'message' => 'Hola', 'created_time' => '2026-11-01T13:01:30+0000']]]);

    app(PostScheduling::class)->retryFailed($target->post->fresh());

    expect($target->fresh()->error_code)->toBe('no_verificable')->and($this->graph->callsTo('POST', '#/feed$#'))->toHaveCount(1);

    app(PostScheduling::class)->retryFailed($target->post->fresh());
    expect($target->fresh()->external_id)->toBe(UD_PAGE.'_901')->and($this->graph->callsTo('POST', '#/feed$#'))->toHaveCount(1);
});

test('en cualquier red, si se rechaza la comprobación de lo enviado antes de editar no se publica', function () {
    $publisher = new class extends FakePublisher
    {
        public bool $refused = false;

        public function findPublished($account, $request): ?PublishResult
        {
            return $this->refused ? throw new PermanentPublishException('Sin permiso de lectura.', 'permisos') : parent::findPublished($account, $request);
        }
    };
    $this->app->instance(ConnectorRegistry::class, (new ConnectorRegistry)->registerPublisher(Network::Facebook, $publisher));
    $publisher->script = [new TransientPublishException('timeout', 'red')];
    $target = udTarget();
    udTick('2026-11-01 13:01:00');
    $publisher->refused = true;
    $target->fresh()->forceFill(['status' => PostStatus::Failed])->save();
    app(PostScheduling::class)->retryFailed($target->post->fresh());

    expect($target->fresh()->error_code)->toBe('no_verificable')->and($publisher->publishCalls)->toBe(1);
});

test('«Ya está publicado» cierra el destino sin llamar a la red, en la web, la API y el MCP', function (string $channel) {
    $target = udFailed(['first_comment' => 'Más en el enlace']);
    $calls = count($this->graph->calls);
    $url = 'https://www.facebook.com/x/posts/901';

    match ($channel) {
        'web' => $this->actingAs($this->user)->postJson(route('workflow.manual.published', [$target->post->uuid, $target->uuid]), ['url' => $url])->assertOk()->assertJsonPath('target.status', 'publicada'),
        'api' => $this->withToken($this->mcpKey($this->user))->postJson("/api/v1/posts/{$target->post->uuid}/targets/{$target->uuid}/manual-published", ['url' => $url])->assertOk(),
        'mcp' => expect($this->callTool($this->mcpKey($this->user), 'mark_post_published', ['post_id' => $target->post->uuid, 'target_id' => $target->uuid, 'url' => $url])[0])->toBeFalse(),
    };

    $fresh = $target->fresh();
    expect($fresh->status)->toBe(PostStatus::Published)->and($fresh->external_url)->toBe($url)->and($fresh->error_message)->toBeNull()
        ->and($fresh->delivery_uncertain)->toBeFalse()->and($fresh->status_note)->toContain('primer comentario')
        ->and($target->post->fresh()->status)->toBe(PostStatus::Published)->and($this->graph->calls)->toHaveCount($calls);
})->with(['web', 'api', 'mcp']);

test('«Publicar igualmente» publica ese destino sin comprobar, en la web, la API y el MCP', function (string $channel) {
    $target = udFailed();
    $other = PostTarget::factory()->create(['post_id' => $target->post_id, 'user_id' => $this->user->id, 'social_account_id' => $this->account->id, 'network' => Network::Facebook, 'content_type' => 'facebook_photo', 'status' => PostStatus::Failed]);
    $body = ['target_id' => $target->uuid, 'force' => true];
    $lookups = count($this->graph->callsTo('GET', '#/posts$#'));

    match ($channel) {
        'web' => $this->actingAs($this->user)->postJson(route('workflow.retry', $target->post->uuid), $body)->assertOk()->assertJsonPath('retried', 1),
        'api' => $this->withToken($this->mcpKey($this->user))->postJson("/api/v1/posts/{$target->post->uuid}/retry", $body)->assertOk(),
        'mcp' => expect($this->callTool($this->mcpKey($this->user), 'retry_post', ['post_id' => $target->post->uuid] + $body)[0])->toBeFalse(),
    };

    expect($target->fresh()->status)->toBe(PostStatus::Published)->and($target->fresh()->external_id)->toBe(UD_PAGE.'_902')
        ->and($this->graph->callsTo('GET', '#/posts$#'))->toHaveCount($lookups)->and($other->fresh()->status)->toBe(PostStatus::Failed);
})->with(['web', 'api', 'mcp']);

test('publicar igualmente exige decir qué destino, y los destinos ajenos no existen', function () {
    $target = udFailed();
    $foreign = PostTarget::factory()->create();
    $key = $this->mcpKey($this->user);
    $retry = fn (array $body) => $this->actingAs($this->user)->postJson(route('workflow.retry', $target->post->uuid), $body);

    $retry(['force' => true])->assertUnprocessable()->assertJsonValidationErrors('target_id');
    $retry(['force' => true, 'target_id' => $foreign->uuid])->assertNotFound();
    expect($this->callTool($key, 'retry_post', ['post_id' => $target->post->uuid, 'force' => true])[0])->toBeTrue()
        ->and($this->callTool($key, 'retry_post', ['post_id' => $target->post->uuid, 'force' => true, 'target_id' => $foreign->uuid])[0])->toBeTrue()
        ->and($target->fresh()->status)->toBe(PostStatus::Failed);
});

test('un fallo sin dudas no se puede dar por publicado y la publicación dice cuáles sí', function () {
    $doubtful = udFailed();
    $clear = udTarget(attrs: ['status' => PostStatus::Failed, 'error_code' => 'rechazada']);

    $this->actingAs($this->user)->postJson(route('workflow.manual.published', [$clear->post->uuid, $clear->uuid]))->assertUnprocessable();
    $key = $this->mcpKey($this->user);
    expect($this->callTool($key, 'get_post', ['post_id' => $doubtful->post->uuid])[1]['targets'][0]['may_be_published'])->toBeTrue()
        ->and($this->callTool($key, 'get_post', ['post_id' => $clear->post->uuid])[1]['targets'][0]['may_be_published'])->toBeFalse();
});

test('un vídeo aceptado que nunca termina de procesarse también deja decidir al usuario', function (string $reference, bool $offered) {
    $target = udTarget(attrs: ['status' => PostStatus::Failed, 'error_code' => 'timeout_procesado', 'external_reference' => $reference]);

    expect($target->mayBePublished())->toBe($offered);
})->with(['aceptado' => ['V1', true], 'subida a medias' => ['subiendo', false]]);
