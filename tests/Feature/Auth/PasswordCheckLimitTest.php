<?php

use App\Models\User;

// N-SG-05: con una sesión abierta (o robada) no se puede adivinar la contraseña a base de intentos.

const PASSWORD_CHECKS = [
    'confirmar' => ['POST', '/confirm-password', 'password', []],
    'cambiar' => ['PUT', '/password', 'current_password', ['password' => 'clave-nueva-22', 'password_confirmation' => 'clave-nueva-22']],
    'eliminar la cuenta' => ['DELETE', '/profile', 'password', []],
];

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->attempt = fn (string $check, string $password, ?User $user = null) => $this->actingAs($user ?? $this->user)->from('/profile')
        ->call(PASSWORD_CHECKS[$check][0], PASSWORD_CHECKS[$check][1], [PASSWORD_CHECKS[$check][2] => $password] + PASSWORD_CHECKS[$check][3]);
});

test('al sexto intento en un minuto ni la contraseña correcta sirve', function (string $check) {
    $field = PASSWORD_CHECKS[$check][2];
    foreach (range(1, 5) as $_) {
        ($this->attempt)($check, 'incorrecta')->assertSessionHasErrors([$field => 'La contraseña es incorrecta.']);
    }
    ($this->attempt)($check, 'password')->assertRedirect('/profile')->assertSessionHasErrors($field);
    expect(session('errors')->first($field))->toContain('Demasiados intentos')->toContain('restablece la contraseña por correo')->and($this->user->fresh())->not->toBeNull();

    $this->travel(61)->seconds();
    ($this->attempt)($check, 'password')->assertSessionHasNoErrors();
})->with(array_keys(PASSWORD_CHECKS));

test('las tres comprobaciones comparten el cupo, que es de cada persona', function () {
    foreach (['confirmar', 'cambiar', 'eliminar la cuenta', 'confirmar', 'cambiar'] as $check) {
        ($this->attempt)($check, 'incorrecta');
    }
    ($this->attempt)('eliminar la cuenta', 'password')->assertSessionHasErrors('password');
    expect($this->user->fresh())->not->toBeNull();
    ($this->attempt)('confirmar', 'password', User::factory()->create())->assertSessionHasNoErrors();
});

test('acertar devuelve el cupo completo', function () {
    foreach ([1, 2] as $_) {
        foreach (range(1, 4) as $_) {
            ($this->attempt)('confirmar', 'incorrecta');
        }
        ($this->attempt)('confirmar', 'password')->assertSessionHasNoErrors();
    }
});

test('dejar el campo vacío no gasta intentos', function () {
    foreach (range(1, 6) as $_) {
        ($this->attempt)('confirmar', '')->assertSessionHasErrors('password');
    }
    ($this->attempt)('confirmar', 'password')->assertSessionHasNoErrors();
});
