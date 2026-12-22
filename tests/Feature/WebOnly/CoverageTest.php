<?php

use App\Mcp\Servers\SchedulerServer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Support\WebOnlyFixture;
use Tests\Support\WebOnlySurfaces;

// Toda herramienta o ruta externa debe estar clasificada: con casos (toca redes) o con el motivo por el que no los necesita.

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    $this->travelTo('2026-12-10 09:00:00');
});

test('cada herramienta del MCP está clasificada frente a las redes que solo se gestionan desde la web', function () {
    $registered = collect((new ReflectionClass(SchedulerServer::class))->getDefaultProperties()['tools'])->map(fn (string $tool) => app($tool)->name());
    $covered = array_keys(WebOnlySurfaces::toolCases(new WebOnlyFixture));

    expect(array_intersect($covered, array_keys(WebOnlySurfaces::UNRELATED_TOOLS)))->toBe([])
        ->and($registered->sort()->values()->all())->toBe(collect([...$covered, ...array_keys(WebOnlySurfaces::UNRELATED_TOOLS)])->sort()->values()->all());
});

test('cada ruta de la API v1 está clasificada frente a las redes que solo se gestionan desde la web', function () {
    $covered = array_keys(WebOnlySurfaces::routeCases(new WebOnlyFixture));
    $names = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'api/'))
        ->map(function ($route) {
            expect($route->getName())->toStartWith('api.', $route->uri().' no tiene un nombre api.*, que es lo que distingue a los clientes externos');

            return substr($route->getName(), 4);
        })->unique()->values();
    $prefixes = array_keys(WebOnlySurfaces::UNRELATED_ROUTES);
    $unrelated = fn (string $name) => array_any($prefixes, fn (string $p) => str_ends_with($p, '.') || $p === 'studio.ai' ? str_starts_with($name, $p) : $name === $p);

    expect($names->reject(fn (string $name) => in_array($name, $covered, true) || $unrelated($name))->values()->all())->toBe([], 'rutas sin clasificar')
        ->and($names->filter(fn (string $name) => in_array($name, $covered, true) && $unrelated($name))->values()->all())->toBe([], 'rutas con dos clasificaciones')
        ->and(collect($covered)->diff($names)->values()->all())->toBe([], 'casos de rutas que ya no existen');
});

test('cada ruta sin sesión de la web está clasificada', function () {
    $open = collect(Route::getRoutes()->getRoutes())
        ->reject(fn ($route) => str_starts_with($route->uri(), 'api/') || collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && preg_match('/^(auth|guest)(:|$)/', $m) === 1))
        ->map(fn ($route) => $route->getName() ?? $route->uri())->unique()->values();
    $listed = array_keys(WebOnlySurfaces::PUBLIC_ROUTES);

    expect($open->reject(fn (string $name) => array_any($listed, fn (string $l) => $l === $name || (str_ends_with($l, '.') && str_starts_with($name, $l))))->values()->all())->toBe([], 'rutas sin clasificar')
        ->and(collect(WebOnlySurfaces::PUBLIC_ROUTES)->filter(fn (string $reason) => $reason === 'covered')->keys()->diff($open)->all())->toBe([], 'casos de rutas que ya no existen');
});
