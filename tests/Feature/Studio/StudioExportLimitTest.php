<?php

use App\Models\Brand;
use App\Models\Studio\DesignExport;
use App\Models\User;
use App\Services\Studio\StudioService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\McpClient;

uses(McpClient::class);

// N-SG-04: el tope de exportaciones en curso por persona vale para todas las vías, no solo para el lote.

const EXPORT_LIMIT_MESSAGE = 'Hay demasiadas exportaciones en curso. Espera a que termine alguna antes de pedir más.';

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    config(['studio.batch.max_active' => 2]);
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->design = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Tope', 'document' => [
        'schema_version' => 2, 'width' => 100, 'height' => 80, 'timeline' => ['fps' => 12, 'audio_tracks' => []],
        'pages' => [['id' => 'one', 'duration' => 1, 'background' => '#ffffff', 'elements' => []]]]]);
    $this->key = $this->mcpKey($this->user, ['designs:read', 'designs:write']);
    $this->payload = ['revision' => 1, 'format' => 'mp4', 'pages' => ['one']];
    $this->via = function (string $channel, string $action, array $data = [], ?DesignExport $export = null): array {
        app('auth')->forgetGuards();
        if ($channel === 'mcp') {
            [$error, $body] = $action === 'render'
                ? $this->callTool($this->key, 'export_design', ['design_id' => $this->design->uuid] + $data)
                : $this->callTool($this->key, 'manage_design_export', ['action' => 'retry', 'export_id' => $export->uuid]);

            return [! $error, is_string($body) ? $body : json_encode($body)];
        }
        $url = $channel === 'api'
            ? ($action === 'render' ? '/api/v1/designs/'.$this->design->uuid.'/exports' : '/api/v1/design-exports/'.$export->uuid.'/retry')
            : ($action === 'render' ? route('studio.exports.render', $this->design) : route('studio.exports.retry', $export));
        $response = $channel === 'api' ? $this->postJson($url, $data, ['Authorization' => 'Bearer '.$this->key]) : $this->actingAs($this->user)->postJson($url, $data);
        expect($response->status())->toBeIn([202, 422]);

        return [$response->status() === 202, (string) $response->json('message')];
    };
});

test('exportar respeta el tope de trabajos en curso', function (string $channel, string $format) {
    $data = ['format' => $format] + $this->payload;
    foreach ([1, 2] as $_) {
        expect(($this->via)($channel, 'render', $data)[0])->toBeTrue();
    }
    [$accepted, $message] = ($this->via)($channel, 'render', $data);
    expect($accepted)->toBeFalse()->and($message)->toContain(EXPORT_LIMIT_MESSAGE)->and(DesignExport::ownedBy($this->user->id)->count())->toBe(2);

    // Lo que ya terminó deja sitio.
    DesignExport::ownedBy($this->user->id)->firstOrFail()->update(['status' => 'ready']);
    expect(($this->via)($channel, 'render', $data)[0])->toBeTrue();
})->with(['web', 'api', 'mcp'])->with(['png', 'mp4']);

test('reintentar respeta el tope de trabajos en curso y no cambia el trabajo rechazado', function (string $channel) {
    ($this->via)($channel, 'render', $this->payload);
    $failed = DesignExport::ownedBy($this->user->id)->firstOrFail();
    $failed->update(['status' => 'failed']);
    foreach ([1, 2] as $_) {
        expect(($this->via)($channel, 'render', $this->payload)[0])->toBeTrue();
    }

    [$accepted, $message] = ($this->via)($channel, 'retry', export: $failed);
    expect($accepted)->toBeFalse()->and($message)->toContain(EXPORT_LIMIT_MESSAGE)->and($failed->fresh()->status)->toBe('failed');

    DesignExport::ownedBy($this->user->id)->whereKeyNot($failed->id)->firstOrFail()->update(['status' => 'ready']);
    expect(($this->via)($channel, 'retry', export: $failed)[0])->toBeTrue()->and($failed->fresh()->status)->toBeIn(['pending', 'processing']);
})->with(['web', 'api', 'mcp']);

test('el tope es por persona', function () {
    foreach ([1, 2] as $_) {
        ($this->via)('web', 'render', $this->payload);
    }
    $other = User::factory()->create();
    $design = app(StudioService::class)->create($other, Brand::factory()->for($other)->create(), ['name' => 'Otro', 'document' => $this->design->document]);
    $this->actingAs($other)->postJson(route('studio.exports.render', $design), $this->payload)->assertAccepted();
});

test('exportar, reintentar y lanzar un lote desde la web comparten un límite por minuto', function () {
    config(['rate_limits.groups.studio-exports' => 3]);
    $export = DesignExport::create(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'design_id' => $this->design->id,
        'revision' => 1, 'format' => 'png', 'pages' => ['one'], 'options' => [], 'status' => 'ready']);
    $this->actingAs($this->user);
    $this->postJson(route('studio.exports.render', $this->design), [])->assertUnprocessable();
    $this->postJson(route('studio.exports.batch', $this->design), [])->assertUnprocessable();
    $retry = $this->postJson(route('studio.exports.retry', $export));
    expect($retry->status())->not->toBe(429);
    foreach ([route('studio.exports.render', $this->design), route('studio.exports.batch', $this->design), route('studio.exports.retry', $export)] as $url) {
        $this->postJson($url, [])->assertStatus(429);
    }
});
