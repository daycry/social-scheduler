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
    config(['rate_limits.guest_auth' => ['per_ip' => 3, 'per_email' => 100]]);
    foreach (range(1, 3) as $i) {
        $this->post($url, ['email' => "persona{$i}@example.com"]);
    }
    $this->from('/origen')->post($url, ['email' => 'otra@example.com'])->assertRedirect('/origen')->assertSessionHasErrors('email');
    expect(session('errors')->first('email'))->toContain('Demasiados intentos');
    $this->postJson($url, ['email' => 'otra@example.com'])->assertStatus(429);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->postJson($url, ['email' => 'otra@example.com'])->assertStatus($url === '/forgot-password' ? 302 : 422);
})->with(['/register', '/forgot-password', '/reset-password']);

test('el límite por correo no se esquiva cambiando de IP ni las mayúsculas', function () {
    config(['rate_limits.guest_auth' => ['per_ip' => 100, 'per_email' => 2]]);
    foreach (['ana@example.com', 'ANA@example.com '] as $i => $email) {
        $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])->post('/forgot-password', ['email' => $email])->assertSessionHasNoErrors();
    }
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->post('/forgot-password', ['email' => 'ana@example.com'])->assertSessionHasErrors('email');
    $this->post('/forgot-password', ['email' => 'otra@example.com'])->assertSessionHasNoErrors();
    $this->post('/forgot-password', ['email' => ['no', 'es', 'texto']])->assertSessionHasErrors('email');
});
