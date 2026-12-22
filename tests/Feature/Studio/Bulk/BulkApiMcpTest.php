<?php

use App\Models\Brand;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\Studio\Design;
use App\Models\Studio\StudioBulkRun;
use App\Models\Studio\StudioDataset;
use App\Models\Studio\StudioDatasetRevision;
use App\Models\User;
use App\Services\Studio\StudioService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\McpClient;

require_once __DIR__.'/../../../Support/StudioBulkFixtures.php';

uses(McpClient::class);

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->account = SocialAccount::factory()->for($this->brand)->create(['network' => 'facebook']);
    $photo = bulkPhoto($this->user, $this->brand, 'uno.jpg');
    $this->design = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Oferta', 'document' => bulkDocument($photo->uuid)]);
    $this->columns = ['Título', 'Precio', 'Foto'];
    $this->rows = [['Pan', '1,20', 'uno.jpg'], ['Leche', '0,95', 'uno.jpg']];
    $this->mapping = ['slots' => [['slot' => 'text:titulo', 'column' => 'Título'], ['slot' => 'field:precio', 'column' => 'Precio'], ['slot' => 'image:foto', 'column' => 'Foto']]];
    $this->publication = ['targets' => [['account_id' => $this->account->uuid]], 'text_column' => 'Título'];
    $this->token = fn (array $abilities) => $this->user->createToken('t', $abilities)->plainTextToken;
});

/** Tabla guardada de la marca, sin pasar por el servicio: este no admite escribir dentro de otra transacción, como la de la prueba. */
function bulkDataset(Brand $brand, array $columns, array $rows): StudioDataset
{
    $json = json_encode(['columns' => array_map(fn (string $label, int $i) => ['id' => 'c'.$i, 'label' => $label], $columns, array_keys($columns)),
        'rows' => array_map(fn (array $row, int $i) => ['id' => 'r'.$i, 'values' => $row], $rows, array_keys($rows))], JSON_THROW_ON_ERROR);
    $scope = ['user_id' => $brand->user_id, 'brand_id' => $brand->id, 'name' => 'Ofertas', 'revision' => 1, 'column_count' => count($columns), 'row_count' => count($rows)];
    $dataset = StudioDataset::create($scope);
    $path = "studio-datasets/{$brand->user_id}/{$brand->id}/".Str::uuid().'.json';
    Storage::disk('local')->put($path, $json);
    StudioDatasetRevision::create($scope + ['dataset_id' => $dataset->id, 'path' => $path, 'sha256' => hash('sha256', $json), 'json_bytes' => strlen($json)]);

    return $dataset;
}

test('la API crea un lote con filas en línea y permite seguirlo hasta el final', function () {
    $token = ($this->token)(['designs:read', 'designs:write', 'posts:write']);
    $path = '/api/v1/studio/designs/'.$this->design->uuid.'/bulk';
    $source = ['columns' => $this->columns, 'rows' => $this->rows];
    $this->withToken($token)->postJson($path.'/preview', ['source' => $source])->assertOk()->assertJsonPath('summary.ready', 2);
    $body = ['request_key' => 'api-1', 'source' => $source, 'mapping' => $this->mapping, 'publication' => $this->publication];
    $id = $this->withToken($token)->postJson($path, $body)->assertCreated()->assertJsonPath('run.status', 'pending')->json('run.id');
    $this->withToken($token)->postJson($path, $body)->assertOk()->assertJsonPath('run.id', $id);

    fakeBulkRenderer();
    finishBulk(StudioBulkRun::withoutUserScope()->where('uuid', $id)->sole());
    $run = $this->withToken($token)->getJson('/api/v1/studio/bulk/'.$id)->assertOk()->assertJsonPath('run.status', 'completed')->assertJsonPath('run.counts.ready', 2)->json('run');
    expect($run['items'][0]['design_id'])->toBeUuid()->and($run['items'][0]['post_id'])->toBeUuid()->and(Post::withoutUserScope()->count())->toBe(2);
    $this->withToken($token)->getJson('/api/v1/brands/'.$this->brand->uuid.'/studio/bulk?limit=1')->assertOk()->assertJsonPath('runs.0.id', $id)->assertJsonPath('total', 1)->assertJsonPath('has_more', false);
});

test('la API exige designs:write para crear y posts:write si deja borradores', function () {
    $path = '/api/v1/studio/designs/'.$this->design->uuid.'/bulk';
    $body = ['request_key' => 'api-1', 'source' => ['columns' => $this->columns, 'rows' => $this->rows], 'mapping' => $this->mapping];
    $read = ($this->token)(['designs:read']);
    $this->withToken($read)->postJson($path.'/preview')->assertOk();
    $this->withToken($read)->postJson($path, $body)->assertForbidden();
    app('auth')->forgetGuards();
    $write = ($this->token)(['designs:read', 'designs:write']);
    $this->withToken($write)->postJson($path, $body + ['publication' => $this->publication])->assertForbidden()->assertJsonPath('message', 'Falta el permiso posts:write.');
    $this->withToken($write)->postJson($path, $body)->assertCreated();
    app('auth')->forgetGuards();
    $full = ($this->token)(['designs:write', 'posts:write']);
    $id = $this->withToken($full)->postJson($path, ['request_key' => 'api-2'] + $body + ['publication' => $this->publication])->assertCreated()->json('run.id');
    app('auth')->forgetGuards();
    $this->withToken($write)->postJson('/api/v1/studio/bulk/'.$id.'/retry')->assertForbidden();
    $this->withToken($write)->postJson('/api/v1/studio/bulk/'.$id.'/cancel')->assertOk()->assertJsonPath('run.status', 'cancelled');
});

test('las cuentas conectadas solo se devuelven con brands:read, y sin él no se pueden revisar publicaciones', function () {
    $path = '/api/v1/studio/designs/'.$this->design->uuid.'/bulk/preview';
    $body = ['source' => ['columns' => $this->columns, 'rows' => $this->rows], 'mapping' => $this->mapping];
    $this->withToken(($this->token)(['designs:read']))->postJson($path, $body)->assertOk()->assertJsonMissingPath('accounts')->assertJsonPath('summary.ready', 2);
    $this->postJson($path, $body + ['publication' => $this->publication])->assertForbidden()->assertJsonPath('message', 'Falta el permiso brands:read.');
    app('auth')->forgetGuards();
    $this->withToken(($this->token)(['designs:read', 'brands:read']))->postJson($path, $body + ['publication' => $this->publication])->assertOk()->assertJsonPath('accounts.0.id', $this->account->uuid);

    app('auth')->forgetGuards();
    $key = $this->mcpKey($this->user, ['designs:read']);
    $design = ['design_id' => $this->design->uuid];
    [$error, $slots] = $this->callTool($key, 'batch_designs', ['action' => 'slots'] + $design);
    expect($error)->toBeFalse()->and($slots)->not->toHaveKey('accounts');
    [$error, $message] = $this->callTool($key, 'batch_designs', ['action' => 'preview', 'publication' => $this->publication] + $design + $body);
    expect($error)->toBeTrue()->and($message)->toContain('brands:read');
});

test('la API y el MCP crean un lote desde una tabla guardada, con sus números como texto', function () {
    $dataset = bulkDataset($this->brand, $this->columns, [['Pan', 1.25, 'uno.jpg'], ['Leche', null, 'uno.jpg']]);
    $token = ($this->token)(['designs:read', 'designs:write']);
    $path = '/api/v1/studio/designs/'.$this->design->uuid.'/bulk';
    $preview = $this->withToken($token)->postJson($path.'/preview', ['source' => ['dataset_id' => $dataset->uuid]])->assertOk();
    expect($preview->json('columns'))->toBe($this->columns)->and($preview->json('rows.1.problems.0.code'))->toBe('empty_value');

    $run = $this->withToken($token)->postJson($path, ['request_key' => 'tabla', 'source' => ['dataset_id' => $dataset->uuid, 'revision' => 1], 'mapping' => $this->mapping])->assertCreated()->json('run');
    expect($run['items'][0]['values'])->toBe(['Pan', '1.25', 'uno.jpg'])->and($run['items'][1]['status'])->toBe('failed');

    app('auth')->forgetGuards();
    [$error, $mcp] = $this->callTool($this->mcpKey($this->user, ['designs:write']), 'batch_designs', ['action' => 'create', 'design_id' => $this->design->uuid, 'request_key' => 'tabla-mcp', 'source' => ['dataset_id' => $dataset->uuid], 'mapping' => $this->mapping]);
    expect($error)->toBeFalse()->and($mcp['items'][0]['values'])->toBe(['Pan', '1.25', 'uno.jpg']);

    $foreign = bulkDataset(Brand::factory()->for($this->user)->create(), $this->columns, $this->rows);
    app('auth')->forgetGuards();
    $this->withToken($token)->postJson($path.'/preview', ['source' => ['dataset_id' => $foreign->uuid]])->assertNotFound();
});

test('el MCP recorre slots, preview, create, get, retry y cancel', function () {
    $key = $this->mcpKey($this->user, ['designs:read', 'designs:write', 'posts:write', 'brands:read']);
    $design = ['design_id' => $this->design->uuid];
    [$error, $slots] = $this->callTool($key, 'batch_designs', ['action' => 'slots'] + $design);
    expect($error)->toBeFalse()->and(array_column($slots['slots'], 'key'))->toBe(['field:precio', 'text:titulo', 'image:foto'])->and($slots['accounts'][0]['id'])->toBe($this->account->uuid);

    $source = ['source' => ['columns' => $this->columns, 'rows' => [['Pan', '1', 'uno.jpg'], ['Leche', '1', 'nada.jpg']]]];
    [$error, $preview] = $this->callTool($key, 'batch_designs', ['action' => 'preview'] + $design + $source);
    expect($error)->toBeFalse()->and($preview['summary'])->toBe(['total' => 2, 'ready' => 1, 'with_problems' => 1])->and($preview)->not->toHaveKeys(['previews', 'assets'])->and(Design::withoutUserScope()->count())->toBe(1);

    $create = ['action' => 'create', 'request_key' => 'mcp-1', 'mapping' => $this->mapping, 'publication' => $this->publication] + $design + $source;
    [$error, $run] = $this->callTool($key, 'batch_designs', $create);
    expect($error)->toBeFalse()->and($run['created'])->toBeTrue()->and($run['counts'])->toMatchArray(['pending' => 1, 'failed' => 1]);
    [, $again] = $this->callTool($key, 'batch_designs', $create);
    expect($again['created'])->toBeFalse()->and($again['id'])->toBe($run['id']);

    [$error, $retried] = $this->callTool($key, 'batch_designs', ['action' => 'retry', 'run_id' => $run['id'], 'items' => [['id' => $run['items'][1]['id'], 'values' => [['column' => 'Foto', 'value' => 'uno.jpg']]]]]);
    expect($error)->toBeFalse()->and($retried['counts']['pending'])->toBe(2);
    fakeBulkRenderer();
    finishBulk(StudioBulkRun::withoutUserScope()->where('uuid', $run['id'])->sole());
    [, $done] = $this->callTool($key, 'batch_designs', ['action' => 'get', 'run_id' => $run['id']]);
    expect($done['status'])->toBe('completed')->and($done['counts']['ready'])->toBe(2)->and(Post::withoutUserScope()->pluck('status')->map->value->unique()->all())->toBe(['borrador']);
    [$error, $list] = $this->callTool($key, 'batch_designs', ['action' => 'list', 'brand' => $this->brand->name]);
    expect($error)->toBeFalse()->and($list['runs'][0]['id'])->toBe($run['id']);
    [$error, $cancelled] = $this->callTool($key, 'batch_designs', ['action' => 'cancel', 'run_id' => $run['id']]);
    expect($error)->toBeFalse()->and($cancelled['status'])->toBe('completed');
});

test('el MCP pide el permiso que falta y no revela lotes ajenos', function () {
    $body = ['design_id' => $this->design->uuid, 'request_key' => 'mcp-1', 'source' => ['columns' => $this->columns, 'rows' => $this->rows], 'mapping' => $this->mapping, 'publication' => $this->publication];
    [$error, $message] = $this->callTool($this->mcpKey($this->user, ['designs:read']), 'batch_designs', ['action' => 'create'] + $body);
    expect($error)->toBeTrue()->and($message)->toContain('designs:write');
    app('auth')->forgetGuards();
    $write = $this->mcpKey($this->user, ['designs:read', 'designs:write']);
    [$error, $message] = $this->callTool($write, 'batch_designs', ['action' => 'create'] + $body);
    expect($error)->toBeTrue()->and($message)->toContain('posts:write');
    app('auth')->forgetGuards();
    [, $run] = $this->callTool($this->mcpKey($this->user, ['designs:write', 'posts:write']), 'batch_designs', ['action' => 'create'] + $body);
    app('auth')->forgetGuards();
    [$error, $message] = $this->callTool($write, 'batch_designs', ['action' => 'retry', 'run_id' => $run['id']]);
    expect($error)->toBeTrue()->and($message)->toContain('posts:write');
    app('auth')->forgetGuards();
    [$error, $message] = $this->callTool($this->mcpKey(User::factory()->create(), ['designs:read']), 'batch_designs', ['action' => 'get', 'run_id' => $run['id']]);
    expect($error)->toBeTrue()->and($message)->toBe('Lote no encontrado.');
});
