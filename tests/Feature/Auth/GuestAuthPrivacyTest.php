<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

// N-SG-06: ni el texto, ni los errores, ni los límites dicen a un visitante qué correos tienen cuenta.

beforeEach(function () {
    Notification::fake();
    $this->user = User::factory()->create(['email' => 'ana@example.com']);
    $this->outcome = function (string $url, array $data): array {
        $response = $this->from('/origen')->post($url, $data);
        session()->isStarted() || session()->start(); // rehidrata la bolsa de errores, que se guarda como texto
        $outcome = [$response->status(), $response->headers->get('Location'), session('status'), session('errors')?->getBag('default')->toArray()];
        session()->forget(['status', 'errors']);

        return $outcome;
    };
});

test('pedir el enlace responde lo mismo exista o no la cuenta, también al repetir', function () {
    $answers = [];
    foreach (['ana@example.com', 'ana@example.com', 'nadie@example.com'] as $email) {
        $answers[] = ($this->outcome)('/forgot-password', ['email' => $email]);
    }

    expect($answers[0])->toBe($answers[2])->and($answers[1])->toBe($answers[2])
        ->and($answers[2][2])->toContain('Si existe una cuenta')->and($answers[2][3])->toBeNull();
    Notification::assertSentToTimes($this->user, ResetPassword::class, 1);
});

test('pedir el enlace no espera al envío del correo: un fallo del servidor de correo no delata la cuenta', function () {
    Password::shouldReceive('sendResetLink')->once()->andThrow(new RuntimeException('SMTP caído'));
    expect(($this->outcome)('/forgot-password', ['email' => 'ana@example.com']))->sequence(
        fn ($status) => $status->toBe(302), fn ($location) => $location->toEndWith('/origen'), fn ($status) => $status->toContain('Si existe una cuenta'), fn ($errors) => $errors->toBeNull(),
    );
});

test('restablecer con un enlace inválido responde lo mismo exista o no la cuenta', function () {
    $data = ['token' => 'inventado', 'password' => 'clave-nueva-22', 'password_confirmation' => 'clave-nueva-22'];
    $existing = ($this->outcome)('/reset-password', ['email' => 'ana@example.com'] + $data);
    $missing = ($this->outcome)('/reset-password', ['email' => 'nadie@example.com'] + $data);

    expect($existing)->toBe($missing)->and($missing[3]['email'][0])->toContain('no es válido o ha caducado');
});

test('registro, recuperación y restablecimiento tienen un límite por IP', function (string $url) {
    config(['rate_limits.guest_auth' => 3]);
    foreach (range(1, 3) as $i) {
        $this->post($url, ['email' => "persona{$i}@example.com"]);
    }
    $this->from('/origen')->post($url, ['email' => 'otra@example.com'])->assertRedirect('/origen')->assertSessionHasErrors('email');
    expect(session('errors')->first('email'))->toContain('Demasiados intentos');
    $this->postJson($url, ['email' => 'otra@example.com'])->assertStatus(429);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->postJson($url, ['email' => 'otra@example.com'])->assertStatus($url === '/forgot-password' ? 302 : 422);
})->with(['/register', '/forgot-password', '/reset-password']);

test('superado el tope por correo la respuesta sigue siendo la misma, pero no se envía nada', function () {
    config(['rate_limits.password_reset_links' => 2]);
    $sent = 0;
    Password::shouldReceive('sendResetLink')->andReturnUsing(function () use (&$sent) {
        $sent++;
    });
    $answers = [];
    foreach (['ana@example.com', 'ANA@example.com', 'ana@example.com', 'ana@example.com'] as $i => $email) {
        $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"]); // ni cambiando de IP
        $answers[] = ($this->outcome)('/forgot-password', ['email' => $email]);
    }

    expect($sent)->toBe(2)->and($answers[3])->toBe($answers[0])->and($answers[0][2])->toContain('Si existe una cuenta');
    ($this->outcome)('/forgot-password', ['email' => 'otra@example.com']);
    expect($sent)->toBe(3);
    $this->post('/forgot-password', ['email' => ['no', 'es', 'texto']])->assertSessionHasErrors('email');
});

test('un visitante no puede impedir que otra persona recupere o cree su cuenta gastando intentos con su correo', function () {
    config(['rate_limits.guest_auth' => 4, 'rate_limits.password_reset_links' => 2]);
    foreach (['/forgot-password', '/reset-password', '/register'] as $url) {
        foreach (range(1, 6) as $_) {
            $this->post($url, ['email' => 'ana@example.com', 'token' => 'inventado', 'password' => 'clave-nueva-22', 'password_confirmation' => 'clave-nueva-22']);
        }
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);
    $this->post('/reset-password', ['token' => Password::createToken($this->user), 'email' => 'ana@example.com', 'password' => 'clave-nueva-22', 'password_confirmation' => 'clave-nueva-22'])
        ->assertRedirect('/login')->assertSessionHasNoErrors();
    $this->postJson('/register', ['name' => 'Ana', 'email' => 'ana@example.com'])->assertStatus(422);
});
