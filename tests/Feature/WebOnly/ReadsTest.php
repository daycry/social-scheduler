<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLog as AuditOutcome;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\McpClient;
use Tests\Support\WebOnlyFixture;
use Tests\Support\WebOnlySurfaces;

uses(McpClient::class);

// Una marca con Instagram y YouTube: ninguna respuesta externa lleva los datos de YouTube y ningún rechazo cambia nada.

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    $this->travelTo('2026-12-10 09:00:00');
    $this->f = new WebOnlyFixture;
    $this->key = $this->f->key();
});

function webOnlyApi(string $method, string $path, array $body = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->json($method, '/api/v1/'.$path, $body, ['Authorization' => 'Bearer '.test()->key]);
}

function assertNoYouTube(string $content, string $where): void
{
    foreach ([WebOnlyFixture::SENTINEL, 'youtu.be', 'youtube.com', 'youtube_', test()->f->yt->uuid, ...WebOnlyFixture::FIGURES] as $needle) {
        $found = $needle === WebOnlyFixture::SENTINEL ? stripos($content, $needle) !== false : str_contains($content, $needle);
        expect($found)->toBeFalse("{$where} contiene «{$needle}»: ".mb_substr($content, 0, 3000));
    }
}

/** Todas las filas de la base salvo las que deja cualquier petición (auditoría y uso de la clave). */
function databaseState(): string
{
    $tables = array_diff(array_map(fn (string $t) => str($t)->afterLast('.')->toString(), DB::getSchemaBuilder()->getTableListing(DB::getSchemaBuilder()->getCurrentSchemaName())),
        ['audit_logs', 'personal_access_tokens', 'cache', 'cache_locks', 'migrations', 'sqlite_sequence']);

    return json_encode(array_map(fn (string $t) => [$t, DB::table($t)->get()], array_values($tables)));
}

test('las lecturas del MCP no contienen nada de YouTube', function () {
    foreach (WebOnlySurfaces::toolCases($this->f) as $tool => $cases) {
        foreach ($cases['read'] ?? [] as $arguments) {
            Cache::flush();
            [$error, $data, $response] = $this->callTool($this->key, $tool, $arguments);
            $where = $tool.' '.json_encode($arguments);
            expect($error)->toBeFalse($where.': '.json_encode($data, JSON_UNESCAPED_UNICODE));
            assertNoYouTube($response->getContent(), $where);
        }
    }
});

test('las lecturas de la API no contienen nada de YouTube', function () {
    foreach (WebOnlySurfaces::routeCases($this->f) as $route => $cases) {
        foreach ($cases['read'] ?? [] as $case) {
            Cache::flush();
            $response = webOnlyApi(...$case);
            $where = $route.' '.json_encode($case);
            expect($response->isSuccessful())->toBeTrue($where.': '.$response->getContent());
            assertNoYouTube($response->getContent(), $where);
        }
    }
});

test('lo que pide o cambia YouTube por el MCP responde 403, queda auditado y no cambia ni encola nada', function () {
    $before = databaseState();
    foreach (WebOnlySurfaces::toolCases($this->f) as $tool => $cases) {
        foreach ($cases['denied'] ?? [] as $arguments) {
            Cache::flush();
            [$error, $data, $response] = $this->callTool($this->key, $tool, $arguments);
            $where = $tool.' '.json_encode($arguments);
            expect($error)->toBeTrue($where)
                ->and($data)->toBe('403: '.WebOnlyFixture::MESSAGE, $where);
            assertNoYouTube($response->getContent(), $where);
            $audit = AuditLog::query()->latest('id')->first();
            expect([$audit->action, $audit->channel])->toBe([$tool, 'mcp'], $where)
                ->and($audit->outcome)->not->toBe(AuditOutcome::OK, $where);
        }
    }

    expect(databaseState())->toBe($before);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

test('lo que pide o cambia YouTube por la API responde 403, queda auditado y no cambia ni encola nada', function () {
    $before = databaseState();
    $rejected = 0;
    foreach (WebOnlySurfaces::routeCases($this->f) as $route => $cases) {
        foreach ($cases['denied'] ?? [] as $case) {
            Cache::flush();
            $response = webOnlyApi(...$case);
            $where = $route.' '.json_encode($case);
            expect($response->status())->toBe(403, $where.': '.$response->getContent())
                ->and($response->json('message'))->toBe(WebOnlyFixture::MESSAGE, $where)
                ->and(AuditLog::query()->where('channel', 'api')->whereNot('outcome', AuditOutcome::OK)->count())->toBe(++$rejected, $where);
            assertNoYouTube($response->getContent(), $where);
        }
    }

    expect(databaseState())->toBe($before);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

test('los recursos ajenos siguen siendo 404: el rechazo de YouTube no delata que existen', function () {
    $this->key = User::factory()->create()->createToken('ajeno', ['*'])->plainTextToken;
    foreach (WebOnlySurfaces::toolCases($this->f) as $tool => $cases) {
        foreach ($cases['denied'] ?? [] as $arguments) {
            // Pedir la red por su nombre, sin ningún recurso, se rechaza igual para cualquiera.
            if (array_diff(array_keys($arguments), ['network', 'view', 'q']) === [] && ($arguments['network'] ?? null) === 'youtube') {
                continue;
            }
            Cache::flush();
            [$error, $data] = $this->callTool($this->key, $tool, $arguments);
            $where = $tool.' '.json_encode($arguments);
            expect($error)->toBeTrue($where)->and(str_contains(json_encode($data, JSON_UNESCAPED_UNICODE), WebOnlyFixture::MESSAGE))->toBeFalse($where.': '.json_encode($data));
        }
    }
    foreach (WebOnlySurfaces::routeCases($this->f) as $route => $cases) {
        foreach ($cases['denied'] ?? [] as $case) {
            Cache::flush();
            $response = webOnlyApi(...$case);
            expect($response->status())->toBe(404, $route.' '.json_encode($case).': '.$response->getContent());
        }
    }
});
