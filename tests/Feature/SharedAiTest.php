<?php

use App\Jobs\Studio\RunStudioAiJob;
use App\Models\Brand;
use App\Models\Studio\BrandKit;
use App\Models\Studio\StudioAiJob;
use App\Models\User;
use App\Services\BrandService;
use App\Services\Studio\StudioAi;
use App\Support\DailyQuota;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    Storage::fake('local');
    config([
        'social.ai.enabled' => true,
        'social.ai.api_key' => 'text-fake-key',
        'social.ai.vision' => true,
        'social.ai.daily_limit' => 10,
        'social.ai.shared_daily_limit' => 10,
        'social.ai.global_daily_limit' => 20,
        'studio.ai.providers.openai.key' => 'image-fake-key',
        'studio.ai.providers.google.key' => 'google-fake-key',
    ]);
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->studio = '/brands/'.$this->brand->uuid.'/studio';
    $this->actingAs($this->user);
});

test('envía la identidad autorizada y redactada en los prompts de texto de ambas superficies', function () {
    BrandKit::query()->create([
        'palette' => [], 'fonts' => [], 'logos' => [],
        'brand_id' => $this->brand->id, 'user_id' => $this->user->id,
        'guidelines' => 'Paleta editorial sobria. Contacto privado editorial@example.test y 600-12-3456.',
        'voice' => 'Cercana y directa. Visita https://privado.example.test/interno',
    ]);
    $other = User::factory()->create();
    $foreign = Brand::factory()->for($other)->create();
    BrandKit::withoutUserScope()->create(['palette' => [], 'fonts' => [], 'logos' => [], 'brand_id' => $foreign->id, 'user_id' => $other->id, 'voice' => 'IDENTIDAD AJENA']);
    Http::fake(['api.anthropic.com/*' => function (Request $request) {
        $content = json_decode($request['messages'][0]['content'], true);
        $text = isset($content['cantidad']) ? '{"headlines":["Titular"],"copies":["Texto"]}' : '{"options":[{"text":"Texto","orden":1}]}';

        return Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]]);
    }]);

    $this->postJson(route('ai.suggest'), ['brand_id' => $this->brand->uuid, 'brief' => 'Presentamos una novedad'])->assertOk();
    $this->postJson($this->studio.'/ai-text', ['action' => 'copy', 'brief' => 'Presentamos una novedad', 'count' => 1])->assertOk();
    $this->postJson(route('ai.suggest'), ['brand_id' => $foreign->uuid, 'brief' => 'Presentamos una novedad'])->assertOk();
    $this->postJson('/brands/'.$foreign->uuid.'/studio/ai-text', ['action' => 'copy', 'brief' => 'Idea'])->assertNotFound();

    $requests = Http::recorded()->map(fn (array $pair) => $pair[0]->data());
    expect($requests)->toHaveCount(3);
    foreach ($requests->take(2) as $payload) {
        $content = $payload['messages'][0]['content'];
        $identity = json_decode($content, true)['identidad_marca'] ?? null;
        expect($identity)->toBeArray()
            ->and($identity['guidelines'])->toContain('Paleta editorial sobria')
            ->and($identity['voice'])->toContain('Cercana y directa')
            ->and($content)->not->toContain('editorial@example.test')
            ->and($content)->not->toContain('600-12-3456')
            ->and($content)->not->toContain('privado.example.test')
            ->and($payload['system'])->toContain('datos')
            ->and($payload['system'])->not->toContain('Cercana y directa');
    }
    expect(json_encode($requests[2]))->not->toContain('IDENTIDAD AJENA');
});

test('el trabajo de imagen conserva una instantánea redactada de la identidad sin cambiar su idempotencia', function () {
    $kit = BrandKit::query()->create([
        'palette' => ['#123456', '#abc', '#00ffaa', 'inválido', '#111111', '#222222', '#333333', '#444444', '#555555', '#666666', '#777777'], 'fonts' => [], 'logos' => [],
        'brand_id' => $this->brand->id, 'user_id' => $this->user->id,
        'guidelines' => 'Colores inspirados en el bosque. https://privado.example.test',
        'voice' => 'Natural y sencilla. 612-34-5678',
    ]);
    $payload = ['provider' => 'openai', 'kind' => 'generate', 'count' => 1, 'prompt' => 'Un árbol al atardecer', 'idempotency_key' => 'shared-identity-1'];
    $job = $this->postJson($this->studio.'/ai-jobs', $payload)->assertAccepted()->json('job.id');
    $kit->update(['guidelines' => 'Una guía que se editó después', 'palette' => ['#000000']]);
    $this->postJson($this->studio.'/ai-jobs', $payload)->assertAccepted()->assertJsonPath('job.id', $job);
    Queue::assertPushed(RunStudioAiJob::class, 1);
    Http::fake(['api.openai.com/*' => Http::response(['data' => []])]);

    app(StudioAi::class)->process(StudioAiJob::query()->where('uuid', $job)->sole()->id);

    Http::assertSent(function (Request $request) {
        $prompt = $request['prompt'];

        return str_contains($prompt, '"identidad_marca"') && str_contains($prompt, 'Un árbol al atardecer')
            && str_contains($prompt, 'Colores inspirados en el bosque') && ! str_contains($prompt, 'Natural y sencilla')
            && str_contains($prompt, '["#123456","#00ffaa","#111111","#222222","#333333","#444444","#555555","#666666"]')
            && ! str_contains($prompt, '#777777')
            && ! str_contains($prompt, 'privado.example.test') && ! str_contains($prompt, '612-34-5678')
            && ! str_contains($prompt, 'Una guía que se editó después');
    });
});

test('texto e imágenes de distintos proveedores comparten saldo y conservan el límite por proveedor', function () {
    config([
        'social.ai.shared_daily_limit' => 4,
        'studio.ai.user_limits.'.$this->user->id.'.openai' => 2,
    ]);
    Http::fake(['api.anthropic.com/*' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => '{"options":[{"text":"Texto","orden":1}]}']]])]);
    $first = ['provider' => 'openai', 'kind' => 'generate', 'count' => 2, 'prompt' => 'En el bosque', 'idempotency_key' => 'shared-openai-1'];
    $job = $this->postJson($this->studio.'/ai-jobs', $first)->assertAccepted()->json('job.id');
    $this->postJson($this->studio.'/ai-jobs', array_replace($first, ['count' => 1, 'idempotency_key' => 'shared-openai-2']))->assertUnprocessable()->assertJsonValidationErrors('count');
    $this->postJson(route('ai.suggest'), ['brief' => 'Novedad'])->assertOk()->assertJsonPath('remaining', 1);
    $this->getJson($this->studio.'/ai')->assertOk()->assertJsonPath('quota', ['daily_limit' => 4, 'used' => 3, 'remaining' => 1])
        ->assertJsonPath('providers.0.remaining', 0)->assertJsonPath('providers.1.remaining', 1)->assertJsonPath('text.remaining', 1);
    $this->postJson($this->studio.'/ai-jobs', ['provider' => 'google', 'kind' => 'generate', 'count' => 1, 'prompt' => 'Un huerto'])->assertAccepted();
    $this->postJson($this->studio.'/ai-jobs', $first)->assertAccepted()->assertJsonPath('job.id', $job);
    $this->postJson(route('ai.suggest'), ['brief' => 'Otra novedad'])->assertUnprocessable()->assertJsonPath('remaining', 0);
    $this->postJson($this->studio.'/ai-jobs', ['provider' => 'google', 'kind' => 'generate', 'count' => 1, 'prompt' => 'Un jardín'])->assertUnprocessable()->assertJsonValidationErrors('count');
    Http::assertSentCount(1);
    Queue::assertPushed(RunStudioAiJob::class, 2);
});

test('la cuota conserva reservas anteriores, fallos ambiguos, reembolsos y el máximo global de texto', function () {
    config(['social.ai.shared_daily_limit' => 4, 'social.ai.global_daily_limit' => 1]);
    $day = now('UTC')->toDateString();
    DailyQuota::add('ai:'.$this->user->id, $day, 1);
    $legacy = ['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'kind' => 'generate',
        'provider' => 'openai', 'model' => 'legacy', 'prompt' => 'Anterior', 'count' => 1,
        'status' => 'failed', 'fingerprint' => str_repeat('a', 64)];
    StudioAiJob::query()->create($legacy + ['error_code' => 'timeout_ambiguous']);
    StudioAiJob::query()->create($legacy + ['error_code' => 'provider_unavailable']);
    StudioAiJob::query()->create(array_replace($legacy, [
        'status' => 'ready', 'count' => 2, 'created_at' => now('UTC')->subDay(),
    ]));
    $this->getJson(route('ai.status'))->assertOk()->assertJsonPath('remaining', 2);
    Http::fake(['api.anthropic.com/*' => Http::sequence()->push([], 529)->pushFailedConnection()]);
    $this->postJson(route('ai.suggest'), ['brief' => 'Reembolsable'])->assertUnprocessable()->assertJsonPath('remaining', 2);
    expect(DailyQuota::used('ai:global', $day))->toBe(0);
    $this->postJson(route('ai.suggest'), ['brief' => 'Resultado incierto'])->assertUnprocessable()->assertJsonPath('remaining', 1);
    expect(DailyQuota::used('ai:global', $day))->toBe(1);
    $this->postJson(route('ai.suggest'), ['brief' => 'Tope global'])->assertUnprocessable()->assertJsonPath('remaining', 1);
    $this->postJson($this->studio.'/ai-jobs', ['provider' => 'google', 'kind' => 'generate', 'prompt' => 'Una planta'])->assertAccepted();
    $this->getJson($this->studio.'/ai')->assertOk()->assertJsonPath('quota.remaining', 0);

    config(['social.ai.api_key' => '', 'studio.ai.providers.openai.key' => '', 'studio.ai.providers.google.key' => '']);
    $this->getJson(route('ai.status'))->assertOk()->assertExactJson(['enabled' => false, 'remaining' => 0, 'vision' => false]);
    $this->getJson($this->studio.'/ai')->assertOk()->assertJsonPath('configured', false)->assertJsonPath('providers.0.remaining', 0)
        ->assertJsonPath('providers.1.remaining', 0)->assertJsonPath('text', ['enabled' => false, 'remaining' => 0, 'vision' => false]);
});

test('borrar una marca conserva el consumo de imagen del día UTC, sin tarifas ya reembolsadas', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-28T23:59:00Z'));
    config(['social.ai.shared_daily_limit' => 6]);
    $remainingBrand = Brand::factory()->for($this->user)->create();

    $create = fn (string $provider, string $prompt, int $count = 1) => $this->postJson($this->studio.'/ai-jobs', [
        'provider' => $provider,
        'kind' => 'generate',
        'prompt' => $prompt,
        'count' => $count,
    ])->assertAccepted()->json('job.id');
    $charged = $create('openai', 'Bosque de robles', 2);
    $ambiguous = $create('google', 'Bosque de pinos');
    $refunded = $create('google', 'Bosque de abetos');
    $pending = $create('openai', 'Bosque de hayas');
    StudioAiJob::query()->where('uuid', $charged)->sole()->update(['status' => 'ready']);
    StudioAiJob::query()->where('uuid', $ambiguous)->sole()->update(['status' => 'failed', 'error_code' => 'timeout_ambiguous']);
    StudioAiJob::query()->where('uuid', $refunded)->sole()->update(['status' => 'failed', 'error_code' => 'rate_limited']);

    $this->getJson(route('ai.status'))->assertOk()->assertJsonPath('remaining', 2);
    $this->delete(route('brands.destroy', $this->brand))->assertRedirect(route('brands.index'));
    foreach ([$charged, $ambiguous, $refunded, $pending] as $id) {
        $this->assertDatabaseMissing('studio_ai_jobs', ['id' => $id]);
    }

    $url = '/brands/'.$remainingBrand->uuid.'/studio/ai';
    $this->getJson($url)->assertOk()->assertJsonPath('quota.used', 4)->assertJsonPath('quota.remaining', 2)
        ->assertJsonPath('providers.0.used', 3)->assertJsonPath('providers.1.used', 1);
    $this->getJson(route('ai.status'))->assertOk()->assertJsonPath('remaining', 2);

    $secondDeletedBrand = Brand::factory()->for($this->user)->create();
    $this->postJson('/brands/'.$secondDeletedBrand->uuid.'/studio/ai-jobs', [
        'provider' => 'openai', 'kind' => 'generate', 'prompt' => 'Bosque de castaños',
    ])->assertAccepted();
    $this->delete(route('brands.destroy', $secondDeletedBrand))->assertRedirect(route('brands.index'));
    $this->getJson($url)->assertOk()->assertJsonPath('quota.used', 5)->assertJsonPath('providers.0.used', 4);

    $this->travelTo(CarbonImmutable::parse('2026-11-29T00:00:05Z'));
    $this->getJson($url)->assertOk()->assertJsonPath('quota.used', 0)->assertJsonPath('quota.remaining', 6)
        ->assertJsonPath('providers.0.used', 0)->assertJsonPath('providers.1.used', 0);
    $this->travelBack();
});

test('el rollback del borrado de marca revierte la transferencia de cuota', function () {
    $this->postJson($this->studio.'/ai-jobs', ['provider' => 'openai', 'kind' => 'generate', 'prompt' => 'Una encina', 'count' => 2])
        ->assertAccepted();

    expect(fn () => DB::transaction(function () {
        app(BrandService::class)->delete($this->brand);
        throw new RuntimeException('Transacción revertida para verificar la cuota');
    }))->toThrow(RuntimeException::class, 'Transacción revertida para verificar la cuota');

    $this->getJson($this->studio.'/ai')->assertOk()->assertJsonPath('quota.used', 2)->assertJsonPath('providers.0.used', 2);
    $this->assertDatabaseHas('brands', ['id' => $this->brand->id]);
    $this->assertDatabaseCount('studio_ai_jobs', 1);
    $this->assertDatabaseCount('studio_ai_deleted_brand_usage', 0);
});

test('un trabajo antiguo conserva la guía de la instantánea y descarta la voz al enviarlo', function () {
    $job = app(StudioAi::class)->create($this->user, $this->brand, [
        'provider' => 'openai', 'kind' => 'generate', 'prompt' => 'Un árbol',
    ]);
    $job->forceFill(['params' => $job->params + ['identidad_marca' => [
        'guidelines' => 'Iluminación suave', 'voice' => 'Una voz que no debe llegar',
    ]]])->save();
    Http::fake(['api.openai.com/*' => Http::response(['data' => []])]);

    app(StudioAi::class)->process($job->id);

    Http::assertSent(fn (Request $request) => str_contains($request['prompt'], 'Iluminación suave')
        && ! str_contains($request['prompt'], 'Una voz que no debe llegar'));
});
