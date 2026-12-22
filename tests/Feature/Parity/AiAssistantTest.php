<?php

use App\Models\Brand;
use App\Models\User;
use App\Support\DailyQuota;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create(['name' => 'Panaderia Sol']);
});

function aiEnable(array $over = []): void
{
    config(['social.ai' => array_merge(['enabled' => true, 'api_key' => 'sk-ant-TEST', 'model' => config('social.ai.model'), 'max_tokens' => 1500, 'daily_limit' => 20], $over)]);
}

test('IA: desactivada por defecto (config) -> status enabled=false y suggest responde 409 sin llamar a nadie', function () {
    expect(config('social.ai.enabled'))->toBeFalse();

    $this->actingAs($this->user)->getJson(route('ai.status'))->assertOk()->assertExactJson(['enabled' => false, 'remaining' => 0, 'vision' => false]);
    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'oferta'])->assertStatus(409)->assertJsonPath('message', 'El asistente IA no está activado.');
});

test('IA: el flag solo no basta, hace falta tambien la clave (y al reves)', function () {
    aiEnable(['api_key' => '']);
    $this->actingAs($this->user)->getJson(route('ai.status'))->assertJson(['enabled' => false]);

    aiEnable(['enabled' => false]);
    $this->actingAs($this->user)->getJson(route('ai.status'))->assertJson(['enabled' => false]);
    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'x'])->assertStatus(409);
});

function suggestionReply(string $text): array
{
    return ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode(['options' => [['text' => $text, 'orden' => 1]]])]]];
}

test('IA: sugiere con la Messages API (cabeceras, modelo, version) y sin datos personales', function () {
    aiEnable();
    Http::fake(['api.anthropic.com/*' => Http::response(suggestionReply('  Hoy pan recien hecho!  '))]);

    $this->actingAs($this->user)->postJson(route('ai.suggest'), [
        'brief' => 'Oferta del dia, escribe a ana@example.com o llama al +34 600 123 456 o mira https://x.test/oferta',
        'brand_id' => $this->brand->uuid, 'network' => 'instagram',
    ])->assertOk()->assertJson(['suggestions' => ['Hoy pan recien hecho!'], 'remaining' => 19]);

    Http::assertSent(function (Request $r) {
        $body = $r->data();
        $content = $body['messages'][0]['content'];
        $input = json_decode($content, true);

        return $r->url() === 'https://api.anthropic.com/v1/messages' && $r->method() === 'POST'
            && $r->header('x-api-key')[0] === 'sk-ant-TEST' && $r->header('anthropic-version')[0] === '2023-06-01'
            && $body['model'] === config('social.ai.model') && $body['max_tokens'] === 3500
            && $input['marca'] === 'Panaderia Sol' && $input['red'] === 'instagram' && $input['limite']['maximo_hashtags'] === 30
            && ! str_contains($content, 'ana@example.com') && ! str_contains($content, '600 123') && ! str_contains($content, 'x.test')
            && ! str_contains(json_encode($body), $this->user->email);
    });
});

test('IA: limite diario por usuario (otro usuario no lo comparte) y se devuelve el cupo si falla el servicio', function () {
    aiEnable(['daily_limit' => 2]);
    Http::fake(['api.anthropic.com/*' => Http::sequence()
        ->push(suggestionReply('uno'))
        ->push(['error' => ['type' => 'overloaded_error']], 529)
        ->push(suggestionReply('dos'))
        ->push(suggestionReply('otro usuario'))]);

    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'a'])->assertOk()->assertJson(['remaining' => 1]);
    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'b'])->assertStatus(422)->assertJson(['remaining' => 1]); // fallo: cupo devuelto
    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'c'])->assertOk()->assertJson(['remaining' => 0]);
    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'd'])->assertStatus(422)->assertJsonPath('message', 'Has alcanzado el límite diario de sugerencias.');
    Http::assertSentCount(3);

    $other = User::factory()->create();
    $this->actingAs($other)->postJson(route('ai.suggest'), ['brief' => 'e'])->assertOk()->assertJson(['suggestions' => ['otro usuario']]);
});

test('IA: validacion del brief y una marca ajena no se envia', function () {
    aiEnable();
    Http::fake(['api.anthropic.com/*' => Http::response(suggestionReply('ok'))]);

    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => ''])->assertStatus(422);
    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => str_repeat('a', 501)])->assertStatus(422);
    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'x', 'network' => 'myspace'])->assertStatus(422);
    Http::assertNothingSent();

    $other = User::factory()->create();
    $foreign = Brand::factory()->for($other)->create(['name' => 'Marca Secreta']);
    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'x', 'brand_id' => $foreign->uuid])->assertOk();
    Http::assertSent(fn (Request $r) => ! str_contains(json_encode($r->data()), 'Marca Secreta'));
});

test('IA: un fallo de red o del servicio da un mensaje legible sin filtrar la clave', function () {
    aiEnable();
    Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['message' => 'invalid x-api-key sk-ant-TEST']], 401)]);

    $res = $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'x'])->assertStatus(422);
    expect($res->getContent())->not->toContain('sk-ant-TEST');

    Http::fake(['api.anthropic.com/*' => fn () => throw new ConnectionException('timeout')]);
    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'x'])->assertStatus(422)->assertJsonPath('message', 'El asistente no responde ahora mismo. Inténtalo de nuevo en unos minutos.');
});

test('IA: exige sesion', function () {
    $this->getJson(route('ai.status'))->assertUnauthorized();
    $this->postJson(route('ai.suggest'), ['brief' => 'x'])->assertUnauthorized();
});

test('IA: C4 tope diario GLOBAL entre usuarios y un reembolso nunca deja el contador en negativo', function () {
    aiEnable(['global_daily_limit' => 2]);
    Http::fake(['api.anthropic.com/*' => Http::response(suggestionReply('ok'))]);
    $other = User::factory()->create();

    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'uno'])->assertOk();
    $this->actingAs($other)->postJson(route('ai.suggest'), ['brief' => 'dos'])->assertOk();
    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'tres'])->assertStatus(422);

    expect(DailyQuota::used('ai:global', now('UTC')->toDateString()))->toBe(2); // la rechazada se devolvio
});

test('IA: C4 un fallo del servicio tras cambiar de dia devuelve la reserva del dia original sin pasar de cero', function () {
    aiEnable();
    Carbon\Carbon::setTestNow('2026-11-01 23:59:59');
    Http::fake(['api.anthropic.com/*' => function () {
        Carbon\Carbon::setTestNow('2026-11-02 00:00:05'); // cambia el dia mientras la llamada esta en vuelo

        return Http::response([], 500);
    }]);

    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'x'])->assertStatus(422);

    expect(DailyQuota::used('ai:'.$this->user->id, '2026-11-01'))->toBe(0)
        ->and(DailyQuota::used('ai:'.$this->user->id, '2026-11-02'))->toBe(0);
    Carbon\Carbon::setTestNow();
});

test('IA: el estado informa de si el modelo admite imágenes', function () {
    aiEnable(['vision' => false]);
    $this->actingAs($this->user)->getJson(route('ai.status'))->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('vision', false);

    aiEnable(['vision' => true]);
    $this->actingAs($this->user)->getJson(route('ai.status'))->assertJsonPath('vision', true);
});

test('sugiere tres enfoques desde el último bloque de texto, en una llamada con esquema y presupuesto de razonamiento', function () {
    aiEnable(['max_tokens' => 1500, 'thinking_tokens' => 2000, 'effort' => 'low']);
    Http::fake(['api.anthropic.com/*' => Http::response([
        'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 34, 'output_tokens' => 56],
        'content' => [
            ['type' => 'thinking', 'thinking' => 'Dato reservado'],
            ['type' => 'text', 'text' => 'Borrador interno'],
            ['type' => 'text', 'text' => json_encode(['options' => [['text' => 'Una corteza crujiente', 'orden' => 1], ['text' => 'Hoy abrimos el horno', 'orden' => 2], ['text' => 'Pan para compartir', 'orden' => 3]]])],
        ],
    ])]);

    $logger = Mockery::spy(LoggerInterface::class);
    Log::shouldReceive('channel')->with('ai')->andReturn($logger);
    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'Pan de masa madre', 'network' => 'instagram'])
        ->assertOk()->assertExactJson(['suggestions' => ['Una corteza crujiente', 'Hoy abrimos el horno', 'Pan para compartir'], 'remaining' => 19]);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r) => $r['max_tokens'] === 3500
        && $r['output_config']['effort'] === 'low'
        && $r['output_config']['format']['type'] === 'json_schema'
        && $r['output_config']['format']['schema']['additionalProperties'] === false
        && ! isset($r['temperature']) && ! isset($r['thinking']) && ! isset($r['tool_choice'])
        && str_contains($r['system'], 'enlace en la bio')
        && ! str_contains($r['system'], 'CamelCase')
        && json_decode($r['messages'][0]['content'], true)['idea'] === 'Pan de masa madre');
    $logger->shouldHaveReceived('info')->once()->with('ai.usage', Mockery::on(fn (array $context) => $context['function'] === 'suggest' && $context['input_tokens'] === 34 && $context['output_tokens'] === 56
        && $context['stop_reason'] === 'end_turn' && isset($context['duration_ms']) && count($context) === 6));
});

test('descarta propuestas que exceden el límite de la red sin truncarlas', function () {
    aiEnable();
    Http::fake(['api.anthropic.com/*' => Http::response([
        'stop_reason' => 'end_turn',
        'content' => [['type' => 'text', 'text' => json_encode(['options' => [['text' => str_repeat('a', 301), 'orden' => 1], ['text' => 'Esta sí cabe', 'orden' => 2]]])]],
    ])]);

    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'Pan', 'network' => 'bluesky'])
        ->assertOk()->assertExactJson(['suggestions' => ['Esta sí cabe'], 'remaining' => 19]);
});

test('retoca una propuesta y restaura los datos personales sin enviarlos al proveedor', function () {
    aiEnable(['effort' => '']);
    $foreign = Brand::factory()->for(User::factory())->create(['name' => 'Marca ajena']);
    Http::fake(['api.anthropic.com/*' => Http::response([
        'stop_reason' => 'end_turn',
        'content' => [['type' => 'text', 'text' => json_encode(['options' => [['text' => 'Escríbenos a [email1] o llama al [teléfono2] y consulta [enlace3]', 'orden' => 1]]])]],
    ])]);

    $this->actingAs($this->user)->postJson('/ai/refine', [
        'text' => 'Contacto: ana@example.com o +34 600 123 456 y https://example.com/pan',
        'goal' => 'warmer', 'brand_id' => $foreign->uuid, 'network' => 'bluesky',
    ])->assertOk()->assertExactJson([
        'suggestions' => ['Escríbenos a ana@example.com o llama al +34 600 123 456 y consulta https://example.com/pan'], 'remaining' => 19,
    ]);

    Http::assertSent(fn (Request $r) => ! isset($r['output_config']['effort'])
        && ! str_contains($r['messages'][0]['content'], 'example.com')
        && ! str_contains($r['messages'][0]['content'], '600 123')
        && ! str_contains($r['messages'][0]['content'], 'Marca ajena')
        && str_contains($r['messages'][0]['content'], '[enlace3]'));
});

test('retocar valida el límite después de restaurar los enlaces', function () {
    aiEnable();
    $url = 'https://example.test/'.str_repeat('a', 275);
    Http::fake(['api.anthropic.com/*' => Http::response(suggestionReply('Mira esto: [enlace1]'))]);

    $this->actingAs($this->user)->postJson(route('ai.refine'), ['text' => "Mira $url", 'goal' => 'clearer', 'network' => 'bluesky'])
        ->assertUnprocessable()->assertJsonPath('remaining', 19)
        ->assertJsonPath('message', fn (string $message) => str_contains($message, '300'));
});

test('un rechazo HTTP registra la operación y el tipo de error sin copiar su mensaje', function () {
    aiEnable();
    $logger = Mockery::spy(LoggerInterface::class);
    Log::shouldReceive('channel')->with('ai')->andReturn($logger);
    Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['type' => 'overloaded_error', 'message' => 'Contenido privado']], 529)]);

    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'Pan'])->assertUnprocessable()->assertJsonPath('remaining', 20);
    $logger->shouldHaveReceived('warning')->once()->with('ai.request_failed', [
        'function' => 'suggest', 'status' => 529, 'error_type' => 'overloaded_error',
    ]);
    $logger->shouldNotHaveReceived('info');
});

test('usa las primeras tres opciones y omite vacíos y marcadores no pedidos sin perder las restantes', function () {
    aiEnable();
    Http::fake(['api.anthropic.com/*' => Http::response([
        'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode(['options' => [
            ['orden' => 1, 'text' => ' '],
            ['orden' => 2, 'text' => 'Mira [enlace]'],
            ['orden' => 3, 'text' => 'Curso 2026-2027: 1.000.000 de ideas'],
            ['orden' => 4, 'text' => 'Segunda propuesta útil'],
            ['orden' => 5, 'text' => 'Tercera propuesta útil'],
            ['orden' => 6, 'text' => 'Fuera del máximo'],
        ]])]],
    ])]);

    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'Curso'])
        ->assertOk()->assertExactJson(['suggestions' => ['Curso 2026-2027: 1.000.000 de ideas', 'Segunda propuesta útil', 'Tercera propuesta útil'], 'remaining' => 19]);
});

test('retocar rechaza antes de reservar si los datos originales ya ocupan el límite', function () {
    aiEnable();
    Http::fake();
    $url = 'https://example.test/'.str_repeat('a', 279);

    $this->actingAs($this->user)->postJson(route('ai.refine'), ['text' => $url, 'goal' => 'shorter', 'network' => 'bluesky'])
        ->assertUnprocessable()->assertJsonPath('remaining', 20)
        ->assertJsonPath('message', fn (string $message) => str_contains($message, 'ocupan todo el límite'));
    Http::assertNothingSent();
});

test('el canal de IA escribe uso de nivel info aunque LOG_LEVEL sea warning', function () {
    aiEnable();
    config(['logging.channels.single.level' => 'warning']);
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ia-uso-'.Str::uuid();
    config(['logging.channels.ai.path' => $base.'.log']);

    Http::fake(['api.anthropic.com/*' => Http::response(suggestionReply('Pan'))]);
    try {
        $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'Idea'])->assertOk();
        $files = glob($base.'-*.log');
        expect($files)->toHaveCount(1)
            ->and(file_get_contents($files[0]))->toContain('INFO: ai.usage');
    } finally {
        Log::forgetChannel('ai');
        foreach (glob($base.'-*.log') as $file) {
            unlink($file);
        }
    }
});

test('sugerir pide escribir sin los datos retirados de la idea', function () {
    aiEnable();
    Http::fake(['api.anthropic.com/*' => Http::response(suggestionReply('Pan recién hecho.'))]);

    $this->actingAs($this->user)->postJson(route('ai.suggest'), ['brief' => 'Pan nuevo en https://pan.example'])->assertOk();

    Http::assertSent(fn (Request $r) => str_contains($r['messages'][0]['content'], '[enlace]')
        && str_contains($r['system'], 'sustituyen datos que no ves: escribe el texto sin ellos'));
});
