<?php

use App\Models\OAuthAuthCode;
use App\Models\PersonalAccessToken;
use App\Models\SocialIdentity;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\BrowserDevice;

require_once __DIR__.'/../Mcp/OAuth/Helpers.php';

// N-SG-07: una sesión abierta no basta para crear un acceso duradero (clave de API o cliente MCP): hay que confirmar la contraseña.

test('crear una clave de API exige la contraseña confirmada y la página lo pide antes', function () {
    $user = User::factory()->create();
    $data = ['name' => 'Clave', 'abilities' => ['posts:read']];

    $this->actingAs($user)->get('/api-keys')->assertInertia(fn (Assert $page) => $page->where('passwordConfirmed', false));
    $this->actingAs($user)->post('/api-keys', $data)->assertRedirect(route('password.confirm'));
    expect($user->tokens()->count())->toBe(0);

    $this->get('/api-keys/confirm')->assertRedirect(route('password.confirm'));
    $this->post('/confirm-password', ['password' => 'password'])->assertRedirect(url('/api-keys/confirm'));
    $this->get('/api-keys/confirm')->assertRedirect(route('api-keys.index'));
    $this->get('/api-keys')->assertInertia(fn (Assert $page) => $page->where('passwordConfirmed', true));
    $this->post('/api-keys', $data)->assertRedirect(route('api-keys.index'))->assertSessionHasNoErrors();
    expect($user->tokens()->count())->toBe(1);
});

test('revocar una clave no pide la contraseña: cerrar un acceso debe ser inmediato', function () {
    $user = User::factory()->create();
    $key = $user->createToken('Clave', ['posts:read'])->accessToken;
    $this->actingAs($user)->delete('/api-keys/'.$key->uuid)->assertRedirect();
    expect($user->tokens()->count())->toBe(0);
});

test('autorizar un cliente MCP desde cero: acceso, contraseña y vuelta al consentimiento con todos sus parámetros', function () {
    $user = User::factory()->create(['password' => 'clave-original-1']);
    $client = oauthClient();
    $params = authorizeParams($client, ['state' => 'a b&c=d/ñ']);
    $browser = new BrowserDevice($this);
    $same = function ($response) use ($params) {
        expect(parse_url($response->headers->get('Location'), PHP_URL_PATH))->toBe('/oauth/authorize')->and(locationQuery($response))->toEqual($params);
    };

    $browser->send('GET', authorizeUrl($params))->assertRedirect('/login');
    $same($browser->send('POST', '/login', ['email' => $user->email, 'password' => 'clave-original-1']));
    $browser->send('GET', authorizeUrl($params))->assertRedirect(route('password.confirm'));
    $same($browser->send('POST', '/confirm-password', ['password' => 'clave-original-1']));
    $browser->send('GET', authorizeUrl($params))->assertOk()->assertInertia(fn (Assert $page) => $page->component('OAuth/Authorize')->where('params.state', $params['state']));
    $approve = $browser->send('POST', '/oauth/authorize', $params + ['decision' => 'approve', 'abilities' => ['posts:read']]);

    expect(locationQuery($approve)['state'])->toBe($params['state']);
    redeem(locationQuery($approve)['code'], $client)->assertOk();
    expect(PersonalAccessToken::count())->toBe(1);
});

test('si la confirmación caduca con el consentimiento abierto, no se autoriza y se vuelve a él con sus parámetros', function () {
    $user = User::factory()->create();
    $params = authorizeParams(oauthClient());
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->get(authorizeUrl($params), ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html'])->assertOk();
    $this->travel(config('auth.password_timeout') + 1)->seconds();

    $this->post('/oauth/authorize', $params + ['decision' => 'approve', 'abilities' => ['posts:read']])->assertRedirect(route('password.confirm'));
    expect(OAuthAuthCode::count())->toBe(0);
    $back = $this->post('/confirm-password', ['password' => 'password']);
    expect(parse_url($back->headers->get('Location'), PHP_URL_PATH))->toBe('/oauth/authorize')->and(locationQuery($back))->toEqual($params);
});

test('quien entra con Google y no conoce su contraseña puede restablecerla y crear su clave', function () {
    Notification::fake();
    $user = User::factory()->create(['password' => 'nunca-la-supo-1']);
    SocialIdentity::create(['user_id' => $user->id, 'provider' => 'google', 'provider_user_id' => 'g-1', 'email' => $user->email, 'linked_at' => now()]);

    $this->post('/forgot-password', ['email' => $user->email]);
    $token = Notification::sent($user, ResetPassword::class)->first()->token;
    $this->post('/reset-password', ['token' => $token, 'email' => $user->email, 'password' => 'ahora-si-la-se-1', 'password_confirmation' => 'ahora-si-la-se-1'])->assertSessionHasNoErrors();

    $this->actingAs($user->fresh())->post('/confirm-password', ['password' => 'ahora-si-la-se-1'])->assertSessionHasNoErrors();
    $this->post('/api-keys', ['name' => 'Clave', 'abilities' => ['posts:read']])->assertRedirect(route('api-keys.index'));
    expect($user->tokens()->count())->toBe(1);
});
