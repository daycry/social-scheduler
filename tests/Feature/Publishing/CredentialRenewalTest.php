<?php

use App\Connectors\ConnectorRegistry;
use App\Connectors\Data\PublishRequest;
use App\Connectors\Data\PublishResult;
use App\Connectors\Data\RefreshResult;
use App\Connectors\Exceptions\ConnectorException;
use App\Connectors\Exceptions\ReconnectRequiredException;
use App\Connectors\Exceptions\ScopeMissingException;
use App\Connectors\Network;
use App\Connectors\Support\StepBudget;
use App\Enums\FirstCommentStatus;
use App\Enums\PostStatus;
use App\Jobs\CollectAccountSnapshot;
use App\Jobs\PollPublishStatus;
use App\Jobs\PostFirstComment;
use App\Jobs\PublishPostTarget;
use App\Models\AccountSnapshot;
use App\Models\Brand;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use App\Models\User;
use App\Notifications\ReconnectRequired;
use App\Services\CredentialRenewal;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Support\FakeCommenter;
use Tests\Support\FakeConnector;
use Tests\Support\FakeInsights;
use Tests\Support\FakePublisher;

// BE-02: unas credenciales rechazadas se renuevan una vez antes de pedir al usuario que reconecte.

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->account = SocialAccount::factory()->for($this->user)->create([
        'brand_id' => $this->brand->id, 'network' => Network::Instagram, 'access_token' => 'viejo', 'refresh_token' => 'renovar',
    ]);
    $this->connector = new FakeConnector('meta', [Network::Instagram, Network::Facebook]);
    $this->publisher = new FakePublisher;
    $this->insights = new FakeInsights;
    $registry = (new ConnectorRegistry)->register($this->connector)->registerPublisher(Network::Instagram, $this->publisher)->registerInsights(Network::Instagram, $this->insights);
    $this->app->instance(ConnectorRegistry::class, $registry);
    $this->rejected = new ReconnectRequiredException('La red rechazó las credenciales.');
});

function renewalTarget(array $attrs = []): PostTarget
{
    $t = test();
    $post = Post::factory()->create(['brand_id' => $t->brand->id, 'user_id' => $t->user->id, 'scheduled_at' => now()->subMinute(), 'status' => PostStatus::Scheduled]);

    return PostTarget::factory()->create(['post_id' => $post->id, 'user_id' => $t->user->id, 'social_account_id' => $t->account->id] + $attrs);
}

function runCredentialJob(object $job): void
{
    app()->call([$job, 'handle']);
}

test('publicar con el token caducado lo renueva y publica en la misma pasada', function () {
    $this->publisher->script = [$this->rejected];
    $target = renewalTarget();

    runCredentialJob(new PublishPostTarget($target->id));

    expect($target->fresh()->status)->toBe(PostStatus::Published)
        ->and($this->account->fresh()->status)->toBe(SocialAccount::STATUS_ACTIVE)->and($this->account->fresh()->access_token)->toBe('new-access')
        ->and($this->connector->refreshed)->toBe([$this->account->id])
        // Antes de repetir el envio se consulta la red.
        ->and($this->publisher->findCalls)->toBe(1);
    Notification::assertNotSentTo($this->user, ReconnectRequired::class);
});

test('si tras renovar la red vuelve a rechazar las credenciales, se pide reconectar sin insistir', function () {
    $this->publisher->script = [$this->rejected, $this->rejected];
    $target = renewalTarget();

    runCredentialJob(new PublishPostTarget($target->id));

    expect($target->fresh()->status)->toBe(PostStatus::Scheduled)->and($target->fresh()->error_code)->toBe('reconexion')
        ->and($this->account->fresh()->status)->toBe(SocialAccount::STATUS_RECONNECT)
        ->and($this->connector->refreshed)->toHaveCount(1);
    Notification::assertSentToTimes($this->user, ReconnectRequired::class, 1);
});

test('si la red no deja renovar o devuelve las mismas credenciales, se pide reconectar', function (?Throwable $error, ?RefreshResult $result) {
    $this->connector->refreshError = $error;
    $this->connector->refreshResult = $result;
    $this->publisher->script = [$this->rejected];
    $target = renewalTarget();

    runCredentialJob(new PublishPostTarget($target->id));

    expect($this->account->fresh()->status)->toBe(SocialAccount::STATUS_RECONNECT)->and($this->publisher->publishCalls)->toBe(1);
})->with([
    'renovación denegada' => [new ReconnectRequiredException('invalid_grant'), null],
    'mismas credenciales' => [null, new RefreshResult('viejo', 'renovar')],
]);

test('si el servidor de la red no responde al renovar, la cuenta no se marca y se reintenta más tarde', function () {
    $this->connector->refreshError = new ConnectorException('Sin respuesta.');
    $this->publisher->script = [$this->rejected];
    $target = renewalTarget();

    runCredentialJob(new PublishPostTarget($target->id));

    $fresh = $target->fresh();
    expect($this->account->fresh()->status)->toBe(SocialAccount::STATUS_ACTIVE)
        ->and($fresh->status)->toBe(PostStatus::Scheduled)->and($fresh->next_attempt_at)->not->toBeNull()
        ->and($fresh->delivery_uncertain)->toBeFalse();
});

test('si otro proceso ya renovó, se usan sus credenciales sin gastar otra renovación', function () {
    $stale = $this->account->fresh();
    $this->account->forceFill(['access_token' => 'de-otro', 'last_refreshed_at' => now()])->save();

    expect(app(CredentialRenewal::class)->renew($stale))->toBeTrue()
        ->and($stale->access_token)->toBe('de-otro')->and($this->connector->refreshed)->toBe([]);
});

test('sondear con el token caducado lo renueva y termina la publicación', function () {
    $this->publisher->pollScript = [$this->rejected, 'done'];
    $target = renewalTarget(['status' => PostStatus::Processing, 'attempts' => 1, 'external_reference' => 'ref', 'started_at' => now()]);

    runCredentialJob(new PollPublishStatus($target->id));

    expect($target->fresh()->status)->toBe(PostStatus::Published)->and($this->account->fresh()->status)->toBe(SocialAccount::STATUS_ACTIVE);
});

test('leer métricas con el token caducado lo renueva y guarda el día', function () {
    $this->insights->errors = [$this->rejected];

    runCredentialJob(new CollectAccountSnapshot($this->account->id, now()->subDay()->format('Y-m-d')));

    expect(AccountSnapshot::withoutUserScope()->count())->toBe(1)->and($this->account->fresh()->status)->toBe(SocialAccount::STATUS_ACTIVE);
});

test('el primer comentario renueva el token caducado y se publica', function () {
    $commenter = new FakeCommenter;
    $commenter->commentScript = [$this->rejected];
    app(ConnectorRegistry::class)->registerPublisher(Network::Instagram, $commenter);
    $target = renewalTarget(['status' => PostStatus::Published, 'external_id' => 'ext-1', 'first_comment' => 'Hola', 'first_comment_status' => FirstCommentStatus::Pending]);

    runCredentialJob(new PostFirstComment($target->id));

    expect($target->fresh()->first_comment_status)->toBe(FirstCommentStatus::Published)->and($this->account->fresh()->status)->toBe(SocialAccount::STATUS_ACTIVE);
});

test('un permiso opcional que falta no renueva nada', function () {
    $calls = 0;
    $work = function () use (&$calls) {
        $calls++;
        throw new ScopeMissingException('Falta el permiso.');
    };

    expect(fn () => app(CredentialRenewal::class)->attempt($this->account, $work))->toThrow(ScopeMissingException::class);
    expect($calls)->toBe(1)->and($this->connector->refreshed)->toBe([]);
});

test('las dos vueltas de una pasada comparten el presupuesto de tiempo, al publicar y al sondear', function (string $script, array $attrs, string $job) {
    $this->publisher = new class extends FakePublisher
    {
        /** @var list<StepBudget> */
        public array $budgets = [];

        public function publish(SocialAccount $account, PublishRequest $request): PublishResult
        {
            $this->budgets[] = $request->budget();

            return parent::publish($account, $request);
        }

        public function poll(SocialAccount $account, PublishRequest $request): PublishResult
        {
            $this->budgets[] = $request->budget();

            return parent::poll($account, $request);
        }
    };
    $this->app->instance(ConnectorRegistry::class, (new ConnectorRegistry)->register($this->connector)->registerPublisher(Network::Instagram, $this->publisher));
    $this->publisher->{$script} = [$this->rejected, 'done'];
    $target = renewalTarget($attrs);

    runCredentialJob(new $job($target->id));

    expect($target->fresh()->status)->toBe(PostStatus::Published)->and($this->publisher->budgets)->toHaveCount(2)
        ->and($this->publisher->budgets[1])->toBe($this->publisher->budgets[0]);
})->with([
    'publicar' => ['script', [], PublishPostTarget::class],
    'sondear' => ['pollScript', ['status' => PostStatus::Processing, 'external_reference' => 'ref'], PollPublishStatus::class],
]);

test('el sondeo repetido tras renovar parte del progreso que guardó la primera vuelta', function () {
    $this->publisher = new class extends FakePublisher
    {
        /** @var list<array<string, mixed>> */
        public array $seen = [];

        public function poll(SocialAccount $account, PublishRequest $request): PublishResult
        {
            $this->seen[] = $request->progress;
            $request->checkpoint(null, ['children' => ['A']]);

            return parent::poll($account, $request);
        }
    };
    $this->app->instance(ConnectorRegistry::class, (new ConnectorRegistry)->register($this->connector)->registerPublisher(Network::Instagram, $this->publisher));
    $this->publisher->pollScript = [$this->rejected, 'done'];
    $target = renewalTarget(['status' => PostStatus::Processing, 'external_reference' => 'ref']);

    runCredentialJob(new PollPublishStatus($target->id));

    expect($this->publisher->seen)->toBe([[], ['children' => ['A']]]);
});

test('si tras renovar no queda tiempo para otra llamada, la segunda vuelta espera al siguiente intento', function () {
    config(['publishing.step_budget_seconds' => 5, 'social.http_timeout' => 15]);
    $this->publisher->script = [$this->rejected];
    $this->publisher->pollScript = [$this->rejected];
    $published = renewalTarget();
    $polled = renewalTarget(['status' => PostStatus::Processing, 'attempts' => 1, 'external_reference' => 'ref', 'started_at' => now()]);

    runCredentialJob(new PublishPostTarget($published->id));
    $this->account->forceFill(['access_token' => 'viejo'])->save();
    $this->connector->refreshResult = new RefreshResult('nuevo-2', 'renovar-2');
    runCredentialJob(new PollPublishStatus($polled->id));

    expect($this->publisher->publishCalls)->toBe(1)->and($this->publisher->pollCalls)->toBe(1)
        ->and($published->fresh()->status)->toBe(PostStatus::Scheduled)->and($published->fresh()->delivery_uncertain)->toBeFalse()
        ->and($polled->fresh()->status)->toBe(PostStatus::Processing)
        ->and($this->account->fresh()->status)->toBe(SocialAccount::STATUS_ACTIVE);
});
