<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Post;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;

/** N-FE-09: páginas de error propias, en español y sin detalles internos; las respuestas JSON no cambian. */
beforeEach(function () {
    config(['app.debug' => false]);
    Route::middleware('web')->get('/_error/{caso}', fn (string $caso) => throw match ($caso) {
        '403' => new AuthorizationException('This action is unauthorized: secreto-interno'),
        '404' => (new ModelNotFoundException)->setModel(Post::class, ['secreto-interno']),
        'firma' => new InvalidSignatureException,
        '419' => new TokenMismatchException('secreto-interno'),
        '500' => new RuntimeException('secreto-interno'),
        default => abort((int) $caso, 'secreto-interno', $caso === '429' ? ['Retry-After' => 12] : []),
    });
});

test('cada error se explica en español sin mostrar detalles internos', function (int $status, string $title) {
    $response = $this->get("/_error/{$status}")->assertStatus($status);

    $response->assertSee($title)->assertSee('Ir al inicio')->assertSee('<html lang="es"', false)
        ->assertDontSee('secreto-interno')->assertDontSee('App\\Models')->assertDontSee('RuntimeException');
})->with([
    [403, 'No tienes permiso'], [404, 'No se ha encontrado'], [419, 'La sesión ha caducado'],
    [429, 'Demasiados intentos'], [500, 'Algo ha fallado'], [503, 'Servicio no disponible'],
    [409, 'No se pudo completar la acción'], [502, 'Algo ha fallado'],
]);

test('la página de límite de intentos indica la espera', function () {
    $this->get('/_error/429')->assertHeader('Retry-After', 12)->assertSee('Espera 12 segundos');
});

test('un enlace firmado caducado o manipulado lo dice y propone pedir otro', function () {
    $this->get('/_error/firma')->assertForbidden()
        ->assertSee('El enlace ha caducado o no es válido. Pide uno nuevo.')
        ->assertDontSee('No tienes permiso');
});

test('una visita de Inertia recibe el código original y una página que no es de Inertia', function () {
    $user = User::factory()->create();
    $version = app(HandleInertiaRequests::class)->version(request()->setUserResolver(fn () => $user));

    $this->actingAs($user)->get('/_error/500', ['X-Inertia' => 'true', 'X-Inertia-Version' => $version])
        ->assertStatus(500)->assertHeaderMissing('X-Inertia');
});

test('las rutas de la API y las peticiones JSON conservan su respuesta JSON', function () {
    $this->getJson('/_error/500')->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
    $this->getJson('/_error/403')->assertForbidden()->assertJsonStructure(['message']);
    $this->get('/api/v1/no-existe')->assertNotFound()->assertHeader('Content-Type', 'application/json');
});
