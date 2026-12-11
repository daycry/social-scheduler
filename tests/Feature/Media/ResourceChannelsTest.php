<?php

use App\Models\Brand;
use App\Models\BrandCollaborator;
use App\Models\MediaAsset;
use App\Models\ResourceFolder;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\McpClient;

uses(McpClient::class);

test('el propietario, el aprobador y el ajeno reciben el mismo aislamiento en cada canal', function (string $role) {
    $owner = User::factory()->create();
    $brand = Brand::factory()->for($owner)->create();
    $actor = $role === 'owner' ? $owner : User::factory()->create();
    if ($role === 'approver') {
        BrandCollaborator::create(['brand_id' => $brand->id, 'user_id' => $actor->id, 'owner_id' => $owner->id]);
    }
    $base = "/brands/$brand->uuid/resources";
    $expected = $role === 'owner' ? 200 : 404;
    $this->actingAs($actor)->getJson($base)->assertStatus($expected);
    $data = ['action' => 'create_folder', 'name' => 'Web'];
    $upload = ['name' => 'x.png', 'mime' => 'image/png', 'size' => 10];
    $this->postJson($base.'/actions', $data)->assertStatus($expected);
    $this->postJson($base.'/uploads', $upload)->assertStatus($role === 'owner' ? 201 : 404);
    $key = $this->mcpKey($actor);
    app('auth')->forgetGuards();
    $this->withToken($key)->getJson('/api/v1/media?brand_id='.$brand->uuid)->assertStatus($expected);
    $api = '/api/v1'.$base;
    $this->getJson($api)->assertStatus($expected);
    if ($role !== 'owner') {
        foreach (['web', 'api'] as $channel) {
            $this->assertDatabaseHas('audit_logs', ['user_id' => $actor->id, 'channel' => $channel, 'action' => 'list_resource_folders', 'outcome' => 'denied']);
        }
    }
    $data['name'] = 'API';
    $this->postJson($api.'/actions', $data)->assertStatus($expected);
    $this->postJson($api.'/uploads', $upload)->assertStatus($role === 'owner' ? 201 : 404);
    foreach ([['action' => 'list_folders'], ['action' => 'create_folder', 'name' => 'MCP'], ['action' => 'upload'] + $upload] as $input) {
        [$failed, $response] = $this->callTool($key, 'manage_resources', $input + ['brand_id' => $brand->uuid]);
        expect($failed)->toBe($role !== 'owner');
        if ($failed) {
            expect($response)->toContain('404');
        }
    }
    [$error, $result] = $this->callTool($key, 'list_media', ['brand_id' => $brand->uuid]);
    expect($error)->toBe($role !== 'owner');
    if ($error) {
        expect($result)->toContain('404');
    }
})->with(['owner', 'approver', 'other']);

test('subir y organizar un recurso por canal conserva el destino y audita la operación', function (string $channel) {
    Storage::fake('local');
    Queue::fake();
    config(['filesystems.media' => 'local']);
    $owner = User::factory()->create();
    $brand = Brand::factory()->for($owner)->create();
    $base = ($channel === 'web' ? '' : '/api/v1')."/brands/$brand->uuid/resources";
    $key = $this->mcpKey($owner);
    if ($channel === 'web') {
        $this->actingAs($owner);
    } else {
        $this->withToken($key);
    }
    $send = function (array $data, bool $upload = false) use ($channel, $base, $brand, $key) {
        if ($channel === 'mcp') {
            [$error, $result] = $this->callTool($key, 'manage_resources', $data + ['brand_id' => $brand->uuid] + ($upload ? ['action' => 'upload'] : []));
            expect($error)->toBeFalse(json_encode($result));

            return $result;
        }

        return $this->postJson($base.($upload ? '/uploads' : '/actions'), $data)->assertStatus($upload ? 201 : 200)->json();
    };
    $folder = $send(['action' => 'create_folder', 'name' => 'Inicial'])['id'];
    $send(['action' => 'rename_folder', 'folder_id' => $folder, 'name' => 'Final']);
    $png = UploadedFile::fake()->image('foto.png')->getContent();
    $ticket = $send(['name' => 'foto.png', 'mime' => 'image/png', 'size' => strlen($png), 'folder_id' => $folder], true);
    app('auth')->forgetGuards();
    if ($channel === 'web') {
        $this->actingAs($owner);
    }
    $response = $this->call('PUT', $ticket['upload']['url'], [], [], [], $channel === 'web' ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$key], $png);
    $response->assertOk();
    $send($ticket['attach']);
    $send(['action' => 'rename_media', 'media_id' => $ticket['id'], 'name' => ' Renombrada.png ']);
    $this->assertDatabaseHas('media_assets', ['uuid' => $ticket['id'], 'original_name' => 'Renombrada.png']);
    expect(StudioAsset::ownedBy($owner)->sole()->folder_id)->not->toBeNull();
    app('auth')->forgetGuards();
    if ($channel === 'mcp') {
        [$error, $tree] = $this->callTool($key, 'manage_resources', ['brand_id' => $brand->uuid, 'action' => 'list_folders']);
        expect($error)->toBeFalse()->and($tree['folders'][0]['name'])->toBe('Final');
    } else {
        if ($channel === 'web') {
            $this->actingAs($owner);
        }
        $this->getJson($base)->assertOk()->assertJsonPath('folders.0.name', 'Final');
        $this->assertDatabaseHas('audit_logs', ['channel' => $channel, 'action' => 'list_resource_folders', 'brand_id' => $brand->id]);
    }
    $this->assertDatabaseHas('audit_logs', ['channel' => $channel, 'brand_id' => $brand->id, 'outcome' => 'ok']);
})->with(['web', 'api', 'mcp']);

test('las habilidades de organización y subida son independientes y los destinos ajenos responden 404', function () {
    $owner = User::factory()->create();
    $brand = Brand::factory()->for($owner)->create();
    $other = Brand::factory()->for($owner)->create();
    $folder = ResourceFolder::create(['brand_id' => $other->id, 'user_id' => $owner->id, 'name' => 'Privada']);
    $read = $this->mcpKey($owner, ['media:read']);
    $write = $this->mcpKey($owner, ['resources:write']);
    $data = ['action' => 'create_folder', 'parent_id' => $folder->uuid, 'name' => 'Hija'];
    $url = '/api/v1/brands/'.$brand->uuid.'/resources';
    $this->withToken($read)->postJson($url.'/actions', $data)->assertForbidden();
    app('auth')->forgetGuards();
    $this->withToken($write)->postJson($url.'/actions', $data)->assertNotFound();
    [$failed, $reason] = $this->callTool($read, 'manage_resources', $data + ['brand_id' => $brand->uuid]);
    expect($failed)->toBeTrue()->and($reason)->toContain('resources:write');
    [$failed, $reason] = $this->callTool($write, 'manage_resources', ['action' => 'upload', 'brand_id' => $brand->uuid]);
    expect($failed)->toBeTrue()->and($reason)->toContain('resources:upload');
    $ticket = ['folder_id' => $folder->uuid, 'mime' => 'image/png', 'name' => 'x.png', 'size' => 50];
    $key = $this->mcpKey($owner, ['resources:upload']);
    app('auth')->forgetGuards();
    $this->withToken($key)->postJson($url.'/uploads', $ticket)->assertNotFound();
    [$failed, $reason] = $this->callTool($key, 'manage_resources', $ticket + ['action' => 'upload', 'brand_id' => $brand->uuid]);
    expect($failed)->toBeTrue()->and($reason)->toContain('404')->and(MediaAsset::ownedBy($owner)->count())->toBe(0);
});

test('cada rechazo de recursos deja el resultado y canal en auditoría', function ($channel) {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    $base = ($channel === 'web' ? '' : '/api/v1')."/brands/$brand->uuid/resources";
    $channel === 'web' ? $this->actingAs($user) : $this->withToken($this->mcpKey($user));
    $create = ['action' => 'create_folder', 'name' => 'A'];
    $this->postJson($base.'/actions', $create)->assertOk();
    foreach ([
        ['actions', $create, 409, 'create_folder'],
        ['actions', ['action' => 'move_media', 'media_id' => (string) Str::uuid7(), 'parent_id' => null], 404, 'move_media'],
        ['uploads', ['name' => 'x'], 422, 'upload_resource'],
    ] as [$path, $data, $status, $action]) {
        $this->postJson("$base/$path", $data)->assertStatus($status);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $user->id, 'channel' => $channel, 'action' => $action, 'outcome' => $status === 404 ? 'denied' : 'error']);
    }
})->with(['web', 'api']);

test('las reservas comparten el throttle de media', function ($prefix) {
    expect(app('router')->getRoutes()->getByName($prefix.'brands.resources.upload')->gatherMiddleware())->toContain('throttle:api.media.store');
})->with(['', 'api.']);
