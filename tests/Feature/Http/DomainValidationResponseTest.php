<?php

use App\Exceptions\PostValidationException;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;

// BE-16: lo que rechaza un servicio se traduce una sola vez en la web, igual que la validación de la petición.

class RejectingController extends Controller
{
    public function store(string $field): never
    {
        throw new PostValidationException([$field => ['Motivo uno.', 'Motivo dos.']]);
    }
}

beforeEach(function () {
    Route::middleware('web')->post('/_rechazo/{field}', [RejectingController::class, 'store']);
    $this->actingAs(User::factory()->create());
    Exceptions::fake();
});

test('un formulario vuelve a su página con los errores por campo y lo escrito, sin contraseñas', function () {
    $this->from('/origen')->post('/_rechazo/texto', ['texto' => 'Hola', 'password' => 'secreta'])
        ->assertRedirect('/origen')->assertSessionHasErrors(['texto' => 'Motivo uno.'])
        ->assertSessionHasInput('texto', 'Hola')->assertSessionMissing('_old_input.password');

    Exceptions::assertNothingReported();
});

test('una petición JSON recibe 422 con los errores por campo', function () {
    $this->postJson('/_rechazo/texto')->assertStatus(422)->assertJsonPath('errors.texto', ['Motivo uno.', 'Motivo dos.']);

    Exceptions::assertNothingReported();
});
