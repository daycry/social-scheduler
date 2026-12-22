<?php

use App\Analytics\Period;
use App\Models\AccountSnapshot;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Canva\CanvaJob;
use App\Models\Competitor;
use App\Models\CompetitorSnapshot;
use App\Models\Post;
use App\Models\PostMetricSnapshot;
use App\Models\PostTarget;
use App\Models\PublishAttempt;
use App\Models\SocialAccount;
use App\Models\Studio\DesignExport;
use App\Models\Studio\DesignRevision;
use App\Models\Studio\StudioAiJob;
use App\Models\Studio\StudioAvStep;
use App\Models\Studio\StudioBulkRun;
use App\Models\Studio\StudioImageJob;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Support\Str;

test('the nine tables use MassPrunable and the prune command is scheduled daily', function () {
    foreach ([AuditLog::class, PublishAttempt::class, StudioAiJob::class, StudioImageJob::class, CanvaJob::class, DesignExport::class, StudioAvStep::class, DesignRevision::class, StudioBulkRun::class] as $model) {
        expect(class_uses_recursive($model))->toContain(MassPrunable::class);
    }
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'model:prune'));
    expect($event)->not->toBeNull()->and($event->expression)->toBe('50 4 * * *');
});

test('audit logs are pruned by age according to config and zero disables pruning', function () {
    $user = User::factory()->create();
    foreach ([400, 10] as $age) {
        AuditLog::query()->create(['user_id' => $user->id, 'channel' => 'mcp', 'action' => 'x', 'outcome' => 'ok', 'created_at' => now()->subDays($age)]);
    }
    config(['retention.audit_logs_days' => 0]);
    $this->artisan('model:prune', ['--model' => [AuditLog::class]])->assertSuccessful();
    expect(AuditLog::query()->count())->toBe(2);

    config(['retention.audit_logs_days' => 365]);
    $this->artisan('model:prune', ['--model' => [AuditLog::class]])->assertSuccessful();
    expect(AuditLog::query()->count())->toBe(1);
});

test('terminal jobs older than the retention are pruned but active ones are kept', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $old = now()->subDays(200);
    foreach (['ready', 'queued'] as $status) {
        StudioAiJob::withoutUserScope()->forceCreate(['user_id' => $user->id, 'brand_id' => $brand->id, 'kind' => 'generate', 'provider' => 'openai', 'model' => 'm', 'prompt' => 'p', 'status' => $status,
            'fingerprint' => md5($status), 'idempotency_key' => md5($status.'k'), 'created_at' => $old, 'updated_at' => $old]);
    }
    $this->artisan('model:prune', ['--model' => [StudioAiJob::class]])->assertSuccessful();
    expect(StudioAiJob::withoutUserScope()->pluck('status')->all())->toBe(['queued']);
});

test('model:prune --pretend runs over all models without errors', function () {
    $this->artisan('model:prune', ['--pretend' => true])->assertSuccessful();
});

test('las entregas y los eventos de webhooks se podan al terminar y pasar el plazo (BE-09)', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $hook = Webhook::withoutUserScope()->forceCreate(['user_id' => $user->id, 'brand_id' => $brand->id, 'name' => 'n', 'url' => 'https://example.com/h', 'events' => ['post.published'], 'secret' => 's']);
    foreach (['vieja' => [120, 'delivered'], 'pendiente' => [120, 'pending'], 'reciente' => [5, 'failed']] as $name => [$age, $status]) {
        $at = now()->subDays($age);
        $event = WebhookEvent::withoutUserScope()->forceCreate(['id' => (string) Str::uuid7(), 'user_id' => $user->id, 'brand_id' => $brand->id, 'event' => 'post.published', 'body' => $name, 'created_at' => $at, 'updated_at' => $at]);
        WebhookDelivery::withoutUserScope()->forceCreate(['user_id' => $user->id, 'webhook_id' => $hook->id, 'webhook_event_id' => $event->id, 'status' => $status, 'created_at' => $at, 'updated_at' => $at]);
    }

    $this->artisan('model:prune', ['--model' => [WebhookDelivery::class]])->assertSuccessful();
    $this->artisan('model:prune', ['--model' => [WebhookEvent::class]])->assertSuccessful();

    expect(WebhookDelivery::withoutUserScope()->pluck('status')->sort()->values()->all())->toBe(['failed', 'pending'])
        ->and(WebhookEvent::withoutUserScope()->pluck('body')->sort()->values()->all())->toBe(['pendiente', 'reciente']);
});

test('las instantáneas se podan pasado el plazo y cada publicación conserva siempre la última (BE-09)', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $account = SocialAccount::factory()->for($user)->create(['brand_id' => $brand->id]);
    $post = Post::factory()->create(['user_id' => $user->id, 'brand_id' => $brand->id]);
    $target = PostTarget::factory()->create(['post_id' => $post->id, 'user_id' => $user->id, 'social_account_id' => $account->id]);
    $competitor = Competitor::withoutUserScope()->forceCreate(['user_id' => $user->id, 'brand_id' => $brand->id, 'network' => 'instagram', 'username' => 'rival']);
    $network = $account->network->value;
    foreach ([1200, 1101, 20] as $age) {
        $date = now()->subDays($age)->toDateString();
        AccountSnapshot::withoutUserScope()->forceCreate(['user_id' => $user->id, 'brand_id' => $brand->id, 'social_account_id' => $account->id, 'network' => $network, 'date' => $date, 'metrics' => []]);
        CompetitorSnapshot::withoutUserScope()->forceCreate(['user_id' => $user->id, 'competitor_id' => $competitor->id, 'date' => $date]);
    }
    foreach ([1200, 1101] as $age) {
        PostMetricSnapshot::withoutUserScope()->forceCreate(['user_id' => $user->id, 'post_target_id' => $target->id, 'social_account_id' => $account->id, 'network' => $network, 'date' => now()->subDays($age)->toDateString(), 'metrics' => ['views' => $age]]);
    }

    $this->artisan('model:prune', ['--model' => [AccountSnapshot::class, CompetitorSnapshot::class, PostMetricSnapshot::class]])->assertSuccessful();

    expect(AccountSnapshot::withoutUserScope()->count())->toBe(1)->and(CompetitorSnapshot::withoutUserScope()->count())->toBe(1)
        ->and(PostMetricSnapshot::withoutUserScope()->get()->pluck('metrics.views')->all())->toBe([1101]);

    // El plazo cubre el mayor periodo de Analítica y el anterior con el que se compara.
    expect((int) config('retention.metric_snapshots_days'))->toBeGreaterThan(Period::MAX_DAYS * 2);
});
