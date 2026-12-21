<?php

use App\Http\IncomingRequest;
use App\Http\Middleware\LimitStudioDatasetPayload;
use App\Models\Brand;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\Support\InputStream;
use Tests\Support\McpClient;

uses(McpClient::class);

// N-SG-14: nadie sin identificar ocupa memoria con un cuerpo grande: ni al capturar la petición ni en los middleware.

/** Petición que cuenta las lecturas de su cuerpo. */
function countedRequest(string $method, string $uri, array $server = [], string $body = '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}'): Request
{
    return new class([], [], [], [], [], $server + ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri, 'HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '203.0.113.9', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream'], $body) extends Request
    {
        public int $reads = 0;

        public function getContent(bool $asResource = false)
        {
            $content = parent::getContent($asResource);
            $this->reads += $content === '' ? 0 : 1; // el cuerpo descartado no cuenta

            return $content;
        }
    };
}

test('sin Bearer se responde 401 sin leer el cuerpo', function (string $method, string $uri) {
    $request = countedRequest($method, $uri);
    $response = app(Kernel::class)->handle($request);

    expect($response->getStatusCode())->toBe(401)->and($request->reads)->toBe(0);
    if ($uri === '/mcp') { // el cliente descubre así el servidor de autorización
        expect((string) $response->headers->get('WWW-Authenticate'))->toContain('resource_metadata=');
    }
})->with([
    'MCP' => ['POST', '/mcp'],
    'crear dataset' => ['POST', '/api/v1/brands/'.Str::uuid7().'/datasets'],
    'cambiar dataset' => ['PUT', '/api/v1/brands/'.Str::uuid7().'/datasets/'.Str::uuid7()],
]);

test('en la web, sin la cookie de sesión se rechaza sin leer el cuerpo', function (string $method, string $uri) {
    $request = countedRequest($method, $uri, ['HTTP_ACCEPT' => 'application/json']);
    $status = app(Kernel::class)->handle($request)->getStatusCode();

    expect($status)->toBeIn([401, 419])->and($request->reads)->toBe(0);
})->with([
    'crear dataset' => ['POST', '/brands/'.Str::uuid7().'/studio/datasets'],
    'cambiar dataset' => ['PUT', '/brands/'.Str::uuid7().'/studio/datasets/'.Str::uuid7()],
]);

test('en la web, con la cookie de sesión el cuerpo llega completo', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();

    $this->actingAs($user)->withCookie(config('session.cookie'), 'una-sesion')->withCredentials()
        ->postJson('/brands/'.$brand->uuid.'/studio/datasets', ['name' => 'Datos'])->assertStatus(422)->assertJsonStructure(['errors' => ['table']])->assertJsonMissingPath('errors.name');
});

test('un Content-Length mayor que el máximo se rechaza sin leer el cuerpo', function (string $uri, int $max) {
    $request = countedRequest('POST', $uri, ['HTTP_AUTHORIZATION' => 'Bearer cualquiera', 'CONTENT_LENGTH' => (string) ($max + 1)]);

    expect(app(Kernel::class)->handle($request)->getStatusCode())->toBe(413)->and($request->reads)->toBe(0);
})->with([
    'MCP' => ['/mcp', LimitStudioDatasetPayload::MAX_MCP_JSON_BYTES],
    'dataset' => ['/api/v1/brands/'.Str::uuid7().'/datasets', LimitStudioDatasetPayload::MAX_JSON_BYTES],
]);

test('el límite por IP de /mcp actúa antes de leer el cuerpo, también con un Bearer inventado', function () {
    config(['services.mcp.per_minute_ip' => 1]);
    app(Kernel::class)->handle(countedRequest('POST', '/mcp', ['HTTP_AUTHORIZATION' => 'Bearer inventado']));
    $request = countedRequest('POST', '/mcp', ['HTTP_AUTHORIZATION' => 'Bearer inventado']);

    expect(app(Kernel::class)->handle($request)->getStatusCode())->toBe(429)->and($request->reads)->toBe(0);
});

test('la captura no lee el cuerpo JSON de esas rutas y sí el de las demás', function (string $uri, bool $reads) {
    [$request, $bytes] = InputStream::with('{"nombre":"valor"}', ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $uri, 'HTTP_HOST' => 'localhost', 'CONTENT_TYPE' => 'application/json'], IncomingRequest::capture(...));

    expect($bytes > 0)->toBe($reads)->and($request->isJson())->toBeTrue()->and($request->path())->toBe(trim($uri, '/'));
})->with([
    ['/mcp', false], ['/api/v1/brands/x/datasets', false], ['/brands/x/studio/datasets/y', false], ['/login', true], ['/api/v1/brands/x/posts', true],
]);

test('con una clave válida el cuerpo llega completo', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->mcpKey($user)];

    $response = app(Kernel::class)->handle(countedRequest('POST', '/api/v1/brands/'.$brand->uuid.'/datasets', $server, json_encode(['name' => 'Datos'])));
    expect($response->getStatusCode())->toBe(422)->and(array_keys(json_decode($response->getContent(), true)['errors']))->toBe(['table']);
    app('auth')->forgetGuards();
    $response = app(Kernel::class)->handle(countedRequest('POST', '/mcp', $server, json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'list_brands', 'arguments' => (object) []]])));
    expect($response->getStatusCode())->toBe(200)->and($response->getContent())->toContain($brand->uuid);
});
