<?php

use App\Models\Brand;
use App\Models\BrandCollaborator;
use App\Models\Studio\DesignShare;
use App\Models\User;
use App\Services\BrandCollaboration;
use App\Services\Studio\StudioCollab;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Tests\Support\McpClient;

uses(McpClient::class);

// N-SG-01: quien no ha demostrado que un email es suyo no recibe los permisos que se conceden a ese email.

beforeEach(function () {
    Notification::fake();
    $this->owner = User::factory()->create();
    $this->brand = Brand::factory()->for($this->owner)->create();
    $this->design = app(StudioService::class)->create($this->owner, $this->brand, ['name' => 'Campaña privada', 'document' => StudioDocument::blank(1080, 1080)]);
    $this->guest = User::factory()->unverified()->create(['email' => 'victima@empresa.com']);
});

test('Email sin verificar: invitar a la marca responde igual que si la cuenta no existiera y no concede nada', function () {
    $this->actingAs($this->owner);
    $url = route('workflow.collaborators.store', $this->brand);
    $unverified = $this->postJson($url, ['email' => $this->guest->email]);
    $missing = $this->postJson($url, ['email' => 'nadie@empresa.com']);

    expect($unverified->status())->toBe($missing->status())->and($unverified->json())->toBe($missing->json())
        ->and(BrandCollaborator::count())->toBe(0);
    Notification::assertNothingSent();
});

test('Email sin verificar: compartir un diseño responde igual que si la cuenta no existiera y no concede nada', function () {
    $this->actingAs($this->owner);
    $url = '/studio/designs/'.$this->design->uuid.'/shares';
    $unverified = $this->postJson($url, ['email' => $this->guest->email, 'role' => 'editor']);
    $missing = $this->postJson($url, ['email' => 'nadie@empresa.com', 'role' => 'editor']);

    expect($unverified->status())->toBe($missing->status())->and($unverified->json())->toBe($missing->json())
        ->and(DesignShare::count())->toBe(0);
    Notification::assertNothingSent();
});

test('Email sin verificar: un permiso ya concedido queda en suspenso hasta volver a verificar', function () {
    $this->guest->forceFill(['email_verified_at' => now()])->save();
    app(BrandCollaboration::class)->invite($this->owner, $this->brand, $this->guest->email);
    app(StudioCollab::class)->share($this->owner, $this->design, $this->guest->email, 'editor');
    $collab = app(StudioCollab::class);
    $access = fn () => [
        'marca' => app(BrandCollaboration::class)->isApprover($this->guest, $this->brand->id),
        'marcas' => count(app(BrandCollaboration::class)->approverBrandIds($this->guest)),
        'avisos' => count(app(BrandCollaboration::class)->approvers($this->brand->id)),
        'diseño' => $collab->role($this->guest, $this->design),
        'compartidos' => count($collab->sharedWith($this->guest)),
    ];
    expect($access())->toBe(['marca' => true, 'marcas' => 1, 'avisos' => 1, 'diseño' => 'editor', 'compartidos' => 1]);

    // Cambiar el email anula la verificación (ProfileController): los permisos no acompañan a una dirección sin demostrar.
    $this->guest->forceFill(['email' => 'otra@empresa.com', 'email_verified_at' => null])->save();
    expect($access())->toBe(['marca' => false, 'marcas' => 0, 'avisos' => 0, 'diseño' => null, 'compartidos' => 0]);

    $this->guest->forceFill(['email_verified_at' => now()])->save();
    expect($access()['diseño'])->toBe('editor');
});

test('Email sin verificar: la API v1 responde 403 en JSON con un motivo claro, también sin cabecera Accept', function () {
    $key = $this->mcpKey($this->guest);
    $response = $this->get('/api/v1/brands', ['Authorization' => 'Bearer '.$key])->assertForbidden();
    expect($response->json('message'))->toContain('Verifica tu correo');

    $this->guest->forceFill(['email_verified_at' => now()])->save();
    app('auth')->forgetGuards();
    $this->get('/api/v1/brands', ['Authorization' => 'Bearer '.$key])->assertOk();
});

test('Email sin verificar: el MCP responde 403 en JSON y no ejecuta herramientas', function () {
    $key = $this->mcpKey($this->guest);
    $response = $this->rpc($key, 'tools/list')->assertForbidden();
    expect($response->json('message'))->toContain('Verifica tu correo');

    $this->guest->forceFill(['email_verified_at' => now()])->save();
    app('auth')->forgetGuards();
    $this->rpc($key, 'tools/list')->assertOk();
});

test('Email sin verificar: ninguna ruta de api/v1 ni el MCP queda sin la comprobación', function () {
    $missing = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => in_array('auth:sanctum', $route->gatherMiddleware(), true))
        ->reject(fn ($route) => in_array('verified.api', $route->gatherMiddleware(), true))
        ->map->uri()->values()->all();

    expect($missing)->toBe([]);
});
