<?php

use App\Connectors\Network;
use App\Jobs\PublishPostTarget;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Support\McpClient;

uses(McpClient::class);

// T-28 · API v1: marcas, cuentas y publicaciones (listar, ver, borrar, cancelar, publicar ya) con el contrato de cursor comun.
// Cada endpoint: exito, otro usuario, otra marca, ability ausente y validacion.

beforeEach(function () {
    Carbon::setTestNow('2026-11-01 12:00:00');
    Queue::fake();
    $this->user = User::factory()->create();
    $this->other = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create(['timezone' => 'UTC']);
    $this->brand2 = Brand::factory()->for($this->user)->create(['timezone' => 'UTC']);
    $this->foreignBrand = Brand::factory()->for($this->other)->create(['timezone' => 'UTC']);
    $this->fb = SocialAccount::factory()->for($this->user)->create(['brand_id' => $this->brand->id, 'network' => Network::Facebook, 'name' => 'Pagina Ana']);
    $this->foreignFb = SocialAccount::factory()->for($this->other)->create(['brand_id' => $this->foreignBrand->id, 'network' => Network::Facebook, 'name' => 'Ajena']);
    $this->key = $this->mcpKey($this->user);
    $this->readKey = $this->mcpKey($this->user, ['posts:read', 'brands:read']);
    $this->noneKey = $this->mcpKey($this->user, ['stats:read']);
    $this->otherKey = $this->mcpKey($this->other);
});

function v1(string $key, string $method, string $uri, array $body = [])
{
    app('auth')->forgetGuards();

    return test()->withToken($key)->json($method, '/api/v1/'.ltrim($uri, '/'), $body);
}

/** Crea un borrador por la propia API y devuelve su id. */
function v1Draft(string $text = 'Hola', ?string $brandId = null, ?string $accountId = null): string
{
    $t = test();

    return v1($t->key, 'POST', 'brands/'.($brandId ?? $t->brand->uuid).'/posts', ['text' => $text, 'schedule' => false, 'targets' => [['account_id' => $accountId ?? $t->fb->uuid, 'content_type' => 'facebook_text']]])
        ->assertCreated()->json('id');
}

test('marcas: lista y detalle solo de las propias, con la ability brands:read', function () {
    $list = v1($this->readKey, 'GET', 'brands')->assertOk()->json('brands');
    expect(array_column($list, 'id'))->toEqualCanonicalizing([$this->brand->uuid, $this->brand2->uuid])->and($list[0])->toHaveKeys(['id', 'name', 'description', 'timezone']);
    v1($this->readKey, 'GET', 'brands/'.$this->brand->uuid)->assertOk()->assertJsonPath('id', $this->brand->uuid);
    v1($this->readKey, 'GET', 'brands/'.$this->foreignBrand->uuid)->assertNotFound();
    v1($this->noneKey, 'GET', 'brands')->assertForbidden();
    v1($this->noneKey, 'GET', 'brands/'.$this->brand->uuid)->assertForbidden();
    app('auth')->forgetGuards();
    $this->flushHeaders()->getJson('/api/v1/brands')->assertUnauthorized();
});

test('cuentas: las de la marca con sus tipos de contenido, sin tokens; marca ajena 404; sin ability 403', function () {
    $res = v1($this->readKey, 'GET', 'brands/'.$this->brand->uuid.'/accounts')->assertOk();
    expect($res->json('accounts.0.id'))->toBe($this->fb->uuid)->and($res->json('accounts.0.content_types'))->toContain('facebook_text')
        ->and($res->getContent())->not->toContain('access_token');
    v1($this->readKey, 'GET', 'brands/'.$this->foreignBrand->uuid.'/accounts')->assertNotFound();
    v1($this->noneKey, 'GET', 'brands/'.$this->brand->uuid.'/accounts')->assertForbidden();
});

test('posts: el listado pagina por cursor (limit, has_more, next_cursor), filtra por estado y solo ve la marca y el usuario', function () {
    $ids = [v1Draft('a'), v1Draft('b'), v1Draft('c')];
    v1Draft('otra marca', $this->brand2->uuid, SocialAccount::factory()->for($this->user)->create(['brand_id' => $this->brand2->id, 'network' => Network::Facebook])->uuid);

    $first = v1($this->readKey, 'GET', 'brands/'.$this->brand->uuid.'/posts?limit=2')->assertOk()->json();
    expect(array_column($first['posts'], 'id'))->toBe([$ids[2], $ids[1]])->and($first['has_more'])->toBeTrue()->and($first['next_cursor'])->toBeString();
    $second = v1($this->readKey, 'GET', 'brands/'.$this->brand->uuid.'/posts?limit=2&cursor='.urlencode($first['next_cursor']))->assertOk()->json();
    expect(array_column($second['posts'], 'id'))->toBe([$ids[0]])->and($second['has_more'])->toBeFalse()->and($second['next_cursor'])->toBeNull();

    v1($this->readKey, 'GET', 'brands/'.$this->brand->uuid.'/posts?status=programada')->assertOk()->assertJsonCount(0, 'posts');
    v1($this->readKey, 'GET', 'brands/'.$this->brand->uuid.'/posts?status=borrador')->assertOk()->assertJsonCount(3, 'posts');
});

test('posts: listado con otra marca 404, ability 403 y validacion 422 (status, limit, cursor)', function () {
    v1($this->readKey, 'GET', 'brands/'.$this->foreignBrand->uuid.'/posts')->assertNotFound();
    v1($this->noneKey, 'GET', 'brands/'.$this->brand->uuid.'/posts')->assertForbidden();
    v1($this->readKey, 'GET', 'brands/'.$this->brand->uuid.'/posts?status=zzz')->assertUnprocessable()->assertJsonValidationErrors('status');
    v1($this->readKey, 'GET', 'brands/'.$this->brand->uuid.'/posts?limit=101')->assertUnprocessable()->assertJsonValidationErrors('limit');
    v1($this->readKey, 'GET', 'brands/'.$this->brand->uuid.'/posts?cursor=no-es-un-cursor')->assertUnprocessable()->assertJsonValidationErrors('cursor');
});

test('posts: crear con la marca en la ruta; marca ajena 404; sin ability 403; validacion 422', function () {
    v1($this->key, 'POST', 'brands/'.$this->foreignBrand->uuid.'/posts', ['text' => 'x', 'schedule' => false, 'targets' => [['account_id' => $this->foreignFb->uuid, 'content_type' => 'facebook_text']]])->assertNotFound();
    v1($this->readKey, 'POST', 'brands/'.$this->brand->uuid.'/posts', ['text' => 'x'])->assertForbidden();
    v1($this->key, 'POST', 'brands/'.$this->brand->uuid.'/posts', ['text' => 'x', 'schedule' => false, 'targets' => 'no'])->assertUnprocessable();
    // Con la cuenta de otro usuario, el servicio responde validacion, nunca crea.
    v1($this->key, 'POST', 'brands/'.$this->brand->uuid.'/posts', ['text' => 'x', 'schedule' => false, 'targets' => [['account_id' => $this->foreignFb->uuid, 'content_type' => 'facebook_text']]])->assertUnprocessable();
    expect(Post::withoutUserScope()->count())->toBe(0);
    v1Draft();
    expect(Post::withoutUserScope()->count())->toBe(1);
});

test('posts: ver uno propio; el de otro usuario 404; sin ability 403', function () {
    $id = v1Draft();
    v1($this->readKey, 'GET', 'posts/'.$id)->assertOk()->assertJsonPath('id', $id)->assertJsonPath('status', 'borrador');
    v1($this->otherKey, 'GET', 'posts/'.$id)->assertNotFound();
    v1($this->noneKey, 'GET', 'posts/'.$id)->assertForbidden();
});

test('posts: borrar un borrador; el ajeno 404; sin ability 403; uno ya publicado 409', function () {
    $id = v1Draft();
    v1($this->readKey, 'DELETE', 'posts/'.$id)->assertForbidden();
    v1($this->otherKey, 'DELETE', 'posts/'.$id)->assertNotFound();
    expect(Post::withoutUserScope()->where('uuid', $id)->first())->not->toBeNull();
    v1($this->key, 'DELETE', 'posts/'.$id)->assertOk()->assertJsonPath('deleted', true);
    expect(Post::withoutUserScope()->where('uuid', $id)->first())->toBeNull();
    v1($this->key, 'DELETE', 'posts/'.$id)->assertNotFound();

    $published = v1Draft('publicado');
    Post::withoutUserScope()->where('uuid', $published)->first()->targets()->update(['status' => 'publicada']);
    v1($this->key, 'DELETE', 'posts/'.$published)->assertStatus(409)->assertJsonMissingPath('errors');
});

test('posts: cancelar la programacion devuelve a borrador; ajeno 404; sin ability 403', function () {
    $id = v1($this->key, 'POST', 'brands/'.$this->brand->uuid.'/posts', ['text' => 'p', 'schedule' => true, 'scheduled_at' => '2026-11-02 10:00',
        'targets' => [['account_id' => $this->fb->uuid, 'content_type' => 'facebook_text']]])->assertCreated()->assertJsonPath('status', 'programada')->json('id');

    v1($this->readKey, 'POST', 'posts/'.$id.'/cancel')->assertForbidden();
    v1($this->otherKey, 'POST', 'posts/'.$id.'/cancel')->assertNotFound();
    v1($this->key, 'POST', 'posts/'.$id.'/cancel')->assertOk()->assertJsonPath('status', 'borrador');
});

test('posts: publicar ya encola el destino; ajeno 404; sin ability 403; un post no valido da 422', function () {
    $id = v1Draft();
    v1($this->readKey, 'POST', 'posts/'.$id.'/publish')->assertForbidden();
    v1($this->otherKey, 'POST', 'posts/'.$id.'/publish')->assertNotFound();
    v1($this->key, 'POST', 'posts/'.$id.'/publish')->assertStatus(202)->assertJsonPath('status', 'programada');
    Queue::assertPushed(PublishPostTarget::class);

    // Uno ya publicado no se vuelve a publicar: error de dominio, no 500.
    $published = v1Draft('publicado');
    Post::withoutUserScope()->where('uuid', $published)->first()->targets()->update(['status' => 'publicada']);
    v1($this->key, 'POST', 'posts/'.$published.'/publish')->assertStatus(409);
});

test('la marca ya no viaja en el cuerpo: POST /posts y POST /series sin marca en la ruta no existen', function () {
    v1($this->key, 'POST', 'posts', ['brand_id' => $this->brand->uuid, 'text' => 'x'])->assertNotFound();
    v1($this->key, 'POST', 'series', ['brand_id' => $this->brand->uuid])->assertStatus(405);
});

test('409 es el estado que no admite la operacion y 422 solo el error de entrada, en la API y en el MCP', function () {
    $id = v1Draft('conflicto');
    // Cancelar un borrador (ya cancelado): no hay programacion que cancelar.
    v1($this->key, 'POST', 'posts/'.$id.'/cancel')->assertStatus(409)->assertJsonPath('message', fn (string $m) => str_contains($m, 'borrador'));
    // Editar un post ya publicado: estado, no entrada.
    Post::withoutUserScope()->where('uuid', $id)->first()->targets()->update(['status' => 'publicada']);
    v1($this->key, 'PUT', 'posts/'.$id, ['text' => 'nuevo', 'schedule' => false, 'targets' => [['account_id' => $this->fb->uuid, 'content_type' => 'facebook_text']]])->assertStatus(409);
    v1($this->key, 'POST', 'posts/'.$id.'/cancel')->assertStatus(409);
    // Una entrada invalida sigue siendo 422 con sus errores por campo.
    $other = v1Draft('otro');
    v1($this->key, 'PUT', 'posts/'.$other, ['text' => 'x', 'schedule' => false, 'targets' => 'no'])->assertUnprocessable()->assertJsonValidationErrors('targets');

    // El MCP distingue el conflicto de estado de un error de datos.
    [$err, $msg] = $this->callTool($this->key, 'delete_post', ['post_id' => $id]);
    expect($err)->toBeTrue()->and($msg)->toStartWith('409:');
    [$err2, $msg2] = $this->callTool($this->key, 'create_post', ['brand_id' => $this->brand->uuid, 'text' => 'x', 'schedule' => false, 'targets' => 'no']);
    expect($err2)->toBeTrue()->and($msg2)->not->toStartWith('409:');
});

test('un cursor de otro listado se rechaza con 422: la identidad (recurso, marca y usuario) va en el cursor', function () {
    foreach (['a', 'b', 'c'] as $t) {
        v1Draft($t);
        v1Draft($t, $this->brand2->uuid, SocialAccount::factory()->for($this->user)->create(['brand_id' => $this->brand2->id, 'network' => Network::Facebook])->uuid);
    }
    $cursor = v1($this->key, 'GET', 'brands/'.$this->brand->uuid.'/posts?limit=1')->assertOk()->json('next_cursor');
    // Misma marca: sirve. Otra marca del mismo usuario: no.
    v1($this->key, 'GET', 'brands/'.$this->brand->uuid.'/posts?limit=1&cursor='.urlencode($cursor))->assertOk();
    v1($this->key, 'GET', 'brands/'.$this->brand2->uuid.'/posts?limit=1&cursor='.urlencode($cursor))->assertUnprocessable()->assertJsonValidationErrors('cursor');
    // Un cursor de la media no vale para los posts, ni al reves.
    $mediaCursor = (function () {
        MediaAsset::factory()->count(2)->for($this->user)->create();

        return v1($this->key, 'GET', 'media?limit=1')->assertOk()->json('next_cursor');
    })->call($this);
    v1($this->key, 'GET', 'brands/'.$this->brand->uuid.'/posts?cursor='.urlencode($mediaCursor))->assertUnprocessable();
    v1($this->key, 'GET', 'media?cursor='.urlencode($cursor))->assertUnprocessable()->assertJsonValidationErrors('cursor');
});
