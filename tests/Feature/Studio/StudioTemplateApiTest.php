<?php

use App\Models\Brand;
use App\Models\User;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('la API lista las plantillas de sistema y crea un diseño con la identidad de la marca', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();
    app(StudioService::class)->updateKit($user, $brand, ['palette' => ['#ffffff', '#2563eb', '#111111']]);
    $headers = ['Authorization' => 'Bearer '.$user->createToken('api', ['designs:read', 'designs:write'])->plainTextToken];

    $templates = $this->getJson('/api/v1/design-templates', $headers)->assertOk()->assertJsonCount(42, 'templates')->json('templates');
    $feed = collect($templates)->firstWhere('key', 'editorial-feed');
    expect($feed)->toMatchArray(['family' => 'Portada editorial', 'format' => 'instagram_feed', 'width' => 1080, 'height' => 1350, 'pages' => 1])
        ->and($feed)->not->toHaveKey('document');

    $url = '/api/v1/brands/'.$brand->uuid.'/designs';
    $this->postJson($url, ['name' => 'Portada', 'template' => 'editorial-feed'], $headers)->assertCreated()
        ->assertJsonPath('document.pages.0.background', '#ffffff');
    $this->postJson($url, ['name' => 'Portada', 'template' => 'no-existe'], $headers)->assertUnprocessable()->assertJsonValidationErrors('template');
    $this->postJson($url, ['name' => 'Portada', 'template' => 'editorial-feed', 'document' => StudioDocument::blank()], $headers)
        ->assertUnprocessable()->assertJsonValidationErrors('template');

    $foreign = Brand::factory()->for(User::factory())->create();
    $this->postJson('/api/v1/brands/'.$foreign->uuid.'/designs', ['name' => 'Portada', 'template' => 'editorial-feed'], $headers)->assertNotFound();
});

test('listar las plantillas por API exige el permiso de lectura de diseños', function () {
    $this->getJson('/api/v1/design-templates')->assertUnauthorized();
    $token = User::factory()->create()->createToken('api', ['posts:read'])->plainTextToken;
    $this->getJson('/api/v1/design-templates', ['Authorization' => 'Bearer '.$token])->assertForbidden();
});
