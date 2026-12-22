<?php

use App\Models\OAuthAuthCode;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Tests\Support\BrowserDevice;

require_once __DIR__.'/../Mcp/OAuth/Helpers.php';

// N-SG-02: cambiar la contraseña es la respuesta a un robo; no puede dejar dentro a quien ya había entrado.

beforeEach(function () {
    $this->user = User::factory()->create(['email' => 'ana@example.com', 'password' => 'clave-original-1']);
    $this->login = fn (bool $remember = false) => tap(new BrowserDevice($this), fn (BrowserDevice $d) => $d
        ->send('POST', '/login', ['email' => 'ana@example.com', 'password' => 'clave-original-1'] + ($remember ? ['remember' => 'on'] : []))
        ->assertRedirect(route('dashboard', absolute: false)));
    $this->change = fn (BrowserDevice $d, array $extra = []) => $d->send('PUT', '/password', $extra + [
        'current_password' => 'clave-original-1', 'password' => 'clave-nueva-22', 'password_confirmation' => 'clave-nueva-22',
    ]);
    $this->reset = fn () => (new BrowserDevice($this))->send('POST', '/reset-password', [
        'token' => Password::createToken($this->user), 'email' => $this->user->email,
        'password' => 'clave-nueva-22', 'password_confirmation' => 'clave-nueva-22',
    ])->assertSessionHasNoErrors()->assertRedirect(route('login'));
    $this->tokens = function () {
        $this->user->createToken('Manual', ['posts:read']);
        [$code,, , $client] = mintCode(user: $this->user);
        redeem($code, $client)->assertOk();
        mintCode(user: $this->user, client: $client);
        expect($this->user->tokens()->count())->toBe(2);
    };
});

test('cambiar la contraseña cierra las demás sesiones y conserva la actual', function () {
    $stolen = ($this->login)();
    $mine = ($this->login)();
    $stolen->send('GET', '/profile')->assertOk();

    ($this->change)($mine)->assertSessionHasNoErrors();

    $stolen->send('GET', '/profile')->assertRedirect(route('login'));
    $mine->send('GET', '/profile')->assertOk();
});

test('cambiar la contraseña invalida el «Recordarme» de los demás y renueva el de la sesión actual', function () {
    $recaller = Auth::guard('web')->getRecallerName();
    $stolen = ($this->login)(remember: true);
    $mine = ($this->login)(remember: true);
    $before = $this->user->fresh()->remember_token;

    ($this->change)($mine)->assertSessionHasNoErrors();

    expect($this->user->fresh()->remember_token)->not->toBe($before)->and($mine->hasCookie($recaller))->toBeTrue();
    $stolen->dropSession();
    $stolen->send('GET', '/profile')->assertRedirect(route('login'));
    $mine->dropSession();
    $mine->send('GET', '/profile')->assertOk();
});

test('cambiar la contraseña no crea un «Recordarme» si la sesión actual no lo tenía', function () {
    $mine = ($this->login)();
    ($this->change)($mine)->assertSessionHasNoErrors();
    expect($mine->hasCookie(Auth::guard('web')->getRecallerName()))->toBeFalse();
});

test('restablecer la contraseña cierra todas las sesiones', function () {
    $stolen = ($this->login)(remember: true);
    ($this->reset)();
    $stolen->send('GET', '/profile')->assertRedirect(route('login'));
});

test('restablecer la contraseña revoca las claves de API, el acceso OAuth y los códigos sin canjear', function () {
    ($this->tokens)();
    ($this->reset)();

    expect($this->user->tokens()->count())->toBe(0)->and(OAuthAuthCode::whereNull('used_at')->count())->toBe(0);
    $this->assertDatabaseHas('audit_logs', ['user_id' => $this->user->id, 'action' => 'auth.password.reset', 'outcome' => 'ok']);
});

test('cambiar la contraseña conserva las claves salvo que se pida cerrarlas', function () {
    ($this->tokens)();
    $other = User::factory()->create();
    $other->createToken('Ajena', ['posts:read']);
    $mine = ($this->login)();

    ($this->change)($mine)->assertSessionHasNoErrors();
    expect($this->user->tokens()->count())->toBe(2);

    $mine->send('PUT', '/password', ['current_password' => 'clave-nueva-22', 'password' => 'clave-nueva-33', 'password_confirmation' => 'clave-nueva-33', 'revoke_access' => true])
        ->assertSessionHasNoErrors();
    expect($this->user->tokens()->count())->toBe(0)->and(OAuthAuthCode::whereNull('used_at')->count())->toBe(0)->and($other->tokens()->count())->toBe(1);
    $this->assertDatabaseHas('audit_logs', ['user_id' => $this->user->id, 'action' => 'auth.password.changed', 'outcome' => 'ok']);
});
