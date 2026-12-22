<?php

use App\Connectors\Network;
use App\Exceptions\PostValidationException;
use App\Jobs\SendUserWeeklyDigest;
use App\Models\Brand;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Ai\AiTask;
use App\Services\AiAssistant;
use App\Support\DailyQuota;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

// Política de cuota de todas las funciones del asistente.
//  - el proveedor respondió (llamada pagada, útil o no): se gastan el cupo del usuario y el global, sin reembolso;
//  - el proveedor rechazó la llamada con HTTP: se devuelven ambos;
//  - timeout o error de conexión (ambiguo, probablemente cobrado): no se devuelve ninguno.

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
    config(['social.ai' => ['enabled' => true, 'api_key' => 'sk-ant-TEST', 'model' => config('social.ai.model'), 'max_tokens' => 1500, 'daily_limit' => 20, 'global_daily_limit' => 0]]);
    $this->user = User::factory()->create();
    $this->ai = app(AiAssistant::class);
    $this->global = fn () => DailyQuota::used('ai:global', now('UTC')->toDateString());
});

test('vaciar la caché no devuelve los usos ya gastados', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => '{"text":"Una costa"}']]])]);
    $this->ai->complete($this->user, AiTask::Digest, 'digest', 'sistema', ['texto' => 'contenido'], 100);

    Cache::flush();

    expect($this->ai->remaining($this->user))->toBe(19)->and(($this->global)())->toBe(1);
});

test('un timeout no devuelve ninguna cuota', function () {
    Http::fake(['api.anthropic.com/*' => fn () => throw new ConnectionException('timeout')]);

    expect(fn () => $this->ai->suggest($this->user, 'una idea'))->toThrow(PostValidationException::class, 'no responde');
    expect($this->ai->remaining($this->user))->toBe(19)->and(($this->global)())->toBe(1);
});

test('un rechazo HTTP del proveedor devuelve ambas cuotas', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['type' => 'overloaded_error']], 529)]);

    expect(fn () => $this->ai->suggest($this->user, 'una idea'))->toThrow(PostValidationException::class, 'saturado');
    expect($this->ai->remaining($this->user))->toBe(20)->and(($this->global)())->toBe(0);
});

test('complete() con una respuesta inutilizable gasta ambas cuotas y no promete devolver el uso', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'cortado']]])]);

    expect(fn () => $this->ai->complete($this->user, AiTask::Digest, 'digest', 'sistema', ['texto' => 'contenido'], 100))
        ->toThrow(PostValidationException::class, 'incompleta');
    expect($this->ai->remaining($this->user))->toBe(19)->and(($this->global)())->toBe(1);
});

test('N respuestas inservibles provocadas por la entrada agotan el cupo del usuario y la global no pasa de N', function () {
    config(['social.ai.daily_limit' => 3, 'social.ai.global_daily_limit' => 100]);
    $brand = Brand::factory()->for($this->user)->create();
    SocialAccount::factory()->for($this->user)->create(['brand_id' => $brand->id, 'network' => Network::Instagram]);
    Http::fake(['api.anthropic.com/*' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'no lo sé']]])]);

    foreach (range(1, 3) as $i) {
        expect(fn () => $this->ai->proposeSchedule($this->user, $brand, 'ayer a las 9'))->toThrow(PostValidationException::class, 'no es válida');
    }
    expect($this->ai->remaining($this->user))->toBe(0)
        ->and(fn () => $this->ai->proposeSchedule($this->user, $brand, 'ayer a las 9'))->toThrow(PostValidationException::class, 'límite diario')
        ->and(($this->global)())->toBe(3);
    Http::assertSentCount(3);
});

test('un 200 sin texto o con motivo de parada inválido siempre gasta ambas cuotas', function (?string $reason, string $message) {
    Http::fake(['api.anthropic.com/*' => Http::response(['stop_reason' => $reason, 'content' => []])]);

    expect(fn () => $this->ai->suggest($this->user, 'una idea'))->toThrow(PostValidationException::class, $message);
    expect($this->ai->remaining($this->user))->toBe(19)->and(($this->global)())->toBe(1);
})->with([
    ['end_turn', 'no es válida'],
    ['schema_enforcement_failed', 'no es válida'],
    ['max_tokens', 'se cortó'],
    ['refusal', 'no puede escribir sobre ese tema'],
]);

test('el texto largo deja una propiedad corta obligatoria al final de cada elemento de lista', function (AiTask $task, array $keys) {
    $lists = [];
    $inspect = function (array $node) use (&$inspect, &$lists): void {
        if (($node['type'] ?? null) === 'array') {
            if ($node['items']['type'] === 'object') {
                $properties = array_keys($node['items']['properties']);
                expect($node['items']['required'])->toBe($properties);
                $lists[] = $properties;
            }
            $inspect($node['items']);
        }
        foreach ($node['properties'] ?? [] as $child) {
            $inspect($child);
        }
    };
    $inspect($task->schema());
    expect($lists)->toBe($keys);
})->with([
    'sugerir' => [AiTask::Suggest, [['text', 'orden']]],
    'retocar' => [AiTask::Refine, [['text', 'orden']]],
    'adaptar' => [AiTask::Adapt, [['text', 'id']]],
    'plan' => [AiTask::Plan, [['text', 'datetime', 'has_time', 'accounts']]],
    'traducir' => [AiTask::Translate, [['text', 'id']]],
    'rellenar' => [AiTask::Fill, [['valores', 'elemento'], ['texto', 'campo']]],
    'programar' => [AiTask::Schedule, []],
    'copies' => [AiTask::Copy, []],
    'alternativo' => [AiTask::Alt, []],
    'resumen' => [AiTask::Digest, []],
]);

test('configura cincuenta segundos para todas las funciones y el resumen soporta el máximo', function () {
    $timeout = (require config_path('social.php'))['ai']['timeout'];
    $job = new SendUserWeeklyDigest($this->user->id, '2026-12-21');

    expect($timeout)->toBe(50)->and($job->timeout)->toBeGreaterThan(55)
        ->and(config('queue.connections.database.retry_after'))->toBeGreaterThan($job->timeout);
});
