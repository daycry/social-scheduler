<?php

use App\Models\AuditLog;
use App\Models\SocialIdentity;
use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\Support\FakePasskeys;

require_once __DIR__.'/Social/SocialTestHelpers.php';
require_once __DIR__.'/../Mcp/OAuth/Helpers.php';

// La confirmación de identidad (`password.confirm`) admite, además de la contraseña, una passkey de la cuenta o un proveedor YA vinculado.

beforeEach(function () {
    enableSocialProviders();
    FakePasskeys::bind();
    $this->user = User::factory()->create(['email' => 'ana@example.com']);
    $this->link = fn (User $user, string $provider, string $id, array $extra = []) => $user->socialIdentities()->create(['provider' => $provider, 'provider_user_id' => $id, 'linked_at' => now()] + $extra);
    $this->confirmed = fn (): bool => session()->has('auth.password_confirmed_at');
    // Sale hacia el proveedor desde la pantalla y vuelve con la identidad que este «devuelve».
    $this->via = function (string $provider, SocialiteUser $social) {
        Socialite::fake($provider.'-login', $social);
        $this->post("/confirm-password/{$provider}")->assertRedirect();

        return $this->get("/auth/{$provider}/callback?code=x&state=y");
    };
    $this->passkey = function (string $credentialId) {
        $this->getJson('/confirm-password/passkey')->assertOk();

        return $this->postJson('/confirm-password/passkey', ['credential' => FakePasskeys::credential($credentialId)]);
    };
});

test('la pantalla solo ofrece lo que la cuenta tiene: proveedores vinculados y activos, y passkeys', function () {
    $this->actingAs($this->user)->get('/confirm-password')->assertInertia(fn (Assert $page) => $page->component('Auth/ConfirmPassword')->where('socialProviders', [])->where('hasPasskeys', false));

    ($this->link)($this->user, 'google', 'g-1');
    ($this->link)($this->user, 'facebook', 'fb-1', ['blocked_at' => now()]);
    FakePasskeys::seed($this->user);
    $this->get('/confirm-password')->assertInertia(fn (Assert $page) => $page->where('socialProviders', ['google'])->where('hasPasskeys', true));

    config(['services.google_login.client_id' => '']);
    $this->get('/confirm-password')->assertInertia(fn (Assert $page) => $page->where('socialProviders', []));
    $this->post('/confirm-password/google')->assertNotFound();
});

test('un proveedor vinculado confirma y vuelve a la acción pedida con sus parámetros, en la misma sesión', function (string $provider, bool $fragment) {
    ($this->link)($this->user, $provider, 'id-1');
    $params = authorizeParams(oauthClient(), ['state' => 'a b&c=d/ñ']);
    $this->actingAs($this->user)->get(authorizeUrl($params))->assertRedirect(route('password.confirm'));
    $session = session()->token();

    $back = ($this->via)($provider, fakeSocialUser('id-1', 'otro-correo@example.com'));

    expect(parse_url($back->headers->get('Location'), PHP_URL_PATH))->toBe('/oauth/authorize')->and(locationQuery($back))->toEqual($params)
        ->and(str_ends_with($back->headers->get('Location'), '#'))->toBe($fragment)->and(session()->token())->toBe($session);
    $this->assertAuthenticatedAs($this->user);
    $this->get(authorizeUrl($params))->assertOk();
    expect(AuditLog::where('action', 'auth.social.confirmed')->sole()->only(['user_id', 'outcome']))->toBe(['user_id' => $this->user->id, 'outcome' => 'ok']);

    $this->travel(config('auth.password_timeout') + 1)->seconds();
    $this->get(authorizeUrl($params))->assertRedirect(route('password.confirm'));
})->with([['google', false], ['facebook', true]]);

test('otra cuenta del proveedor no confirma, ni cambia de sesión, ni vincula ni crea nada', function (string $case) {
    ($this->link)($this->user, 'google', 'g-1');
    $other = User::factory()->create(['email' => 'luis@example.com']);
    $social = match ($case) {
        'de otra persona' => tap(fakeSocialUser('g-2', 'luis@example.com', true), fn () => ($this->link)($other, 'google', 'g-2')),
        'sin vincular, con el mismo correo' => fakeSocialUser('g-3', 'ana@example.com', true),
        'sin cuenta' => fakeSocialUser('g-4', 'nadie@example.com', true),
        'sin identificador' => fakeSocialUser('', 'ana@example.com', true),
    };
    $counts = [User::count(), SocialIdentity::count()];

    $this->actingAs($this->user)->from('/profile')->delete('/user/passkeys/'.fake()->uuid())->assertRedirect(route('password.confirm'));
    ($this->via)('google', $social)->assertRedirect(route('password.confirm'))->assertSessionHasErrors('social');

    expect(($this->confirmed)())->toBeFalse()->and([User::count(), SocialIdentity::count()])->toBe($counts);
    $this->assertAuthenticatedAs($this->user);
    expect(AuditLog::where('action', 'auth.social.confirmed')->sole()->outcome)->toBe('denied');
    // El destino pendiente se conserva para confirmar de otra forma.
    $this->post('/confirm-password', ['password' => 'password'])->assertRedirect(url('/profile'));
})->with(['de otra persona', 'sin vincular, con el mismo correo', 'sin cuenta', 'sin identificador']);

test('una identidad desvinculada o de un proveedor sin vincular no sirve para confirmar', function () {
    ($this->link)($this->user, 'google', 'g-1', ['blocked_at' => now()]);
    $this->actingAs($this->user)->post('/confirm-password/google')->assertNotFound();
    $this->post('/confirm-password/facebook')->assertNotFound();

    // Desvinculada mientras se estaba en el proveedor.
    $identity = ($this->link)($this->user, 'facebook', 'fb-1');
    Socialite::fake('facebook-login', fakeSocialUser('fb-1'));
    $this->post('/confirm-password/facebook')->assertRedirect();
    $identity->forceFill(['blocked_at' => now()])->save();
    $this->get('/auth/facebook/callback')->assertSessionHasErrors('social');
    expect(($this->confirmed)())->toBeFalse()->and($identity->fresh()->isBlocked())->toBeTrue();
});

test('la vuelta del proveedor vale una sola vez y no confirma si no se pidió desde la pantalla', function () {
    ($this->link)($this->user, 'google', 'g-1');
    Socialite::fake('google-login', fakeSocialUser('g-1'));
    $this->actingAs($this->user)->get('/auth/google/callback?code=x&state=y')->assertRedirect(route('dashboard', absolute: false));
    expect(($this->confirmed)())->toBeFalse();

    ($this->via)('google', fakeSocialUser('g-1'));
    expect(($this->confirmed)())->toBeTrue();
    session()->forget('auth.password_confirmed_at');
    $this->get('/auth/google/callback?code=x&state=y');
    expect(($this->confirmed)())->toBeFalse();
});

test('con el proveedor real, un state que no es el de la sesión no confirma', function () {
    ($this->link)($this->user, 'google', 'g-1');
    $http = fn () => new Client(['handler' => HandlerStack::create(new MockHandler([
        new Response(200, [], json_encode(['access_token' => 'tok', 'token_type' => 'bearer'])),
        new Response(200, [], json_encode(['sub' => 'g-1', 'email' => 'ana@example.com', 'email_verified' => true])),
    ]))]);
    Socialite::extend('google-login', fn () => Socialite::buildProvider(GoogleProvider::class, (array) config('services.google_login'))->setHttpClient($http()));

    // Cada petición construye su proveedor, como en producción (si no, comprobaría la petición anterior).
    $back = function (string $state) {
        Socialite::forgetDrivers();

        return $this->get('/auth/google/callback?code=abc&state='.$state);
    };

    $this->actingAs($this->user)->post('/confirm-password/google')->assertRedirect();
    $state = session('state');
    $back('otro')->assertRedirect(route('password.confirm'))->assertSessionHasErrors('social');
    expect(($this->confirmed)())->toBeFalse();
    // Tampoco el bueno: el intento anterior ya lo gastó.
    $back($state);
    expect(($this->confirmed)())->toBeFalse();

    Socialite::forgetDrivers();
    $this->post('/confirm-password/google')->assertRedirect();
    $back(session('state'))->assertSessionHasNoErrors();
    expect(($this->confirmed)())->toBeTrue();
});

test('cancelar en el proveedor vuelve a la pantalla con un aviso', function () {
    ($this->link)($this->user, 'google', 'g-1');
    Socialite::fake('google-login', fakeSocialUser('g-1'));
    $this->actingAs($this->user)->post('/confirm-password/google')->assertRedirect();
    $this->get('/auth/google/callback?error=access_denied')->assertRedirect(route('password.confirm'))->assertSessionHasErrors(['social' => 'Has cancelado el inicio de sesión con Google.']);
    expect(($this->confirmed)())->toBeFalse();
});

test('si la sesión se cerró en el camino, la vuelta no confirma ni inicia sesión', function () {
    ($this->link)($this->user, 'google', 'g-1');
    Socialite::fake('google-login', fakeSocialUser('g-1'));

    $this->withSession(['social.intent' => 'confirm'])->get('/auth/google/callback?code=x&state=y')->assertRedirect('/login')->assertSessionHasErrors('email');
    $this->assertGuest();
});

test('una passkey de la cuenta confirma y devuelve la acción pedida', function () {
    FakePasskeys::seed($this->user, 'Mía', 'cred-a');
    $this->actingAs($this->user)->get('/api-keys/confirm')->assertRedirect(route('password.confirm'));
    $session = session()->token();

    ($this->passkey)('cred-a')->assertOk()->assertExactJson(['redirect' => url('/api-keys/confirm')]);

    expect(($this->confirmed)())->toBeTrue()->and(session()->token())->toBe($session);
    $this->post('/api-keys', ['name' => 'Clave', 'abilities' => ['posts:read']])->assertRedirect(route('api-keys.index'));
    expect(AuditLog::where('action', 'auth.passkey.confirmed')->sole()->user_id)->toBe($this->user->id)
        ->and(AuditLog::where('action', 'auth.passkey.login')->exists())->toBeFalse();
});

test('la passkey de otra persona, un reto gastado o una firma inválida no confirman', function () {
    $other = User::factory()->create();
    FakePasskeys::seed($other, 'Suya', 'cred-otra');
    FakePasskeys::seed($this->user, 'Mía', 'cred-a');
    $this->actingAs($this->user);

    ($this->passkey)('cred-otra')->assertStatus(422);
    $this->assertAuthenticatedAs($this->user);
    FakePasskeys::$verifyFailure = 'crypto';
    ($this->passkey)('cred-a')->assertStatus(422)->assertJsonPath('message', 'No se pudo confirmar con la passkey. Inténtalo de nuevo o usa otra forma.');
    FakePasskeys::$verifyFailure = null;
    $this->postJson('/confirm-password/passkey', ['credential' => FakePasskeys::credential('cred-a')])->assertStatus(422);
    $this->postJson('/confirm-password/passkey', ['credential' => ['id' => 'x']])->assertStatus(422);

    expect(($this->confirmed)())->toBeFalse()
        ->and(AuditLog::where('action', 'auth.passkey.confirm_failed')->pluck('detail')->all())->toBe(['unknown_credential', 'verification_failed', 'session_expired']);
});

test('las opciones de la passkey solo admiten las de la cuenta', function () {
    $mine = FakePasskeys::seed($this->user, 'Mía', 'cred-a');
    FakePasskeys::seed(User::factory()->create(), 'Suya', 'cred-otra');

    $allowed = $this->actingAs($this->user)->getJson('/confirm-password/passkey')->assertOk()->assertJsonPath('options.userVerification', 'required')->json('options.allowCredentials');
    expect(array_column($allowed, 'id'))->toBe([$mine->credential_id]);
});

test('las formas de confirmar exigen sesión, tienen límite por persona y serializan los retos', function () {
    $this->getJson('/confirm-password/passkey')->assertUnauthorized();
    $this->postJson('/confirm-password/passkey', [])->assertUnauthorized();
    $this->post('/confirm-password/google')->assertRedirect('/login');

    foreach (['password.confirm.passkey.options', 'password.confirm.passkey', 'password.confirm.social'] as $name) {
        expect(Route::getRoutes()->getByName($name)->gatherMiddleware())->toContain('auth')->toContain('throttle:identity-confirm');
    }
    foreach (['password.confirm.passkey.options', 'password.confirm.passkey'] as $name) {
        expect(Route::getRoutes()->getByName($name)->locksFor())->toBe(5);
    }
});
