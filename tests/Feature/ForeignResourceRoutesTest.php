<?php

use App\Models\Brand;
use App\Models\BrandCollaborator;
use App\Models\DataExport;
use App\Models\Studio\DesignExport;
use App\Models\Studio\DesignLink;
use App\Models\Studio\DesignShare;
use App\Models\User;
use App\Services\Sites\SiteService;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Support\McpClient;

uses(McpClient::class);

/** N-PR-18: rutas que cambian accesos o entregan ficheros y que ningun test nombraba. Lo ajeno responde 404 y no cambia. */
beforeEach(function () {
    Mail::fake();
    Storage::fake('local');
    [$this->owner, $this->stranger] = User::factory()->count(2)->create()->all();
    $this->brand = Brand::factory()->for($this->owner)->create();
    $this->strangerBrand = Brand::factory()->for($this->stranger)->create();
});

function foreignDesign(User $user, Brand $brand): string
{
    return app(StudioService::class)->create($user, $brand, ['name' => 'Privado', 'document' => StudioDocument::blank(1080, 1080)])->uuid;
}

it('un sitio ajeno no deja cambiar su acceso ni sus tokens', function () {
    $site = app(SiteService::class)->create($this->owner, $this->brand, 'Mi sitio', 'mi-sitio');
    $this->actingAs($this->owner)->post(route('sites.tokens.store', $site), ['label' => 'Cliente', 'days' => 3])->assertSessionHas('site_token');
    $token = $site->tokens()->firstOrFail();
    $access = $site->fresh()->access;

    $this->actingAs($this->stranger);
    $this->putJson(route('sites.access', $site), ['access' => 'password', 'password' => 'una-clave-larga'])->assertNotFound();
    $this->postJson(route('sites.tokens.store', $site), ['label' => 'Intruso', 'days' => 3])->assertNotFound();
    $this->deleteJson(route('sites.tokens.destroy', [$site, $token]))->assertNotFound();

    expect($site->fresh()->access)->toBe($access)->and($site->tokens()->pluck('label')->all())->toBe(['Cliente']);
});

it('un diseño ajeno no deja crear enlaces ni cambiar o quitar accesos', function () {
    $design = foreignDesign($this->owner, $this->brand);
    $guest = User::factory()->create();
    $this->actingAs($this->owner);
    $this->postJson("/studio/designs/$design/shares", ['email' => $guest->email, 'role' => 'reader'])->assertSuccessful();
    $this->postJson(route('studio.links.store', $design), ['role' => 'reader'])->assertSuccessful();
    $share = $this->getJson("/studio/designs/$design/shares")->json('shares.0.id');
    $link = $this->getJson("/studio/designs/$design/links")->json('links.0.id');
    expect($share)->toBeString()->and($link)->toBeString();

    $this->actingAs($this->stranger);
    $own = foreignDesign($this->stranger, $this->strangerBrand);
    // Con el diseño de otro, y con uno propio pero el acceso o el enlace de otro.
    foreach ([$design, $own] as $parent) {
        $this->patchJson(route('studio.shares.update', [$parent, $share]), ['role' => 'editor'])->assertNotFound();
        $this->deleteJson(route('studio.shares.destroy', [$parent, $share]))->assertNotFound();
        $this->deleteJson(route('studio.links.destroy', [$parent, $link]))->assertNotFound();
    }
    $this->postJson(route('studio.links.store', $design), ['role' => 'reader'])->assertNotFound();

    expect(DesignShare::withoutGlobalScopes()->pluck('role')->all())->toBe(['reader'])
        ->and(DesignLink::withoutGlobalScopes()->whereNull('revoked_at')->count())->toBe(1);
});

it('una exportacion ajena no se reintenta ni se descarga con otro propietario en la URL', function () {
    $this->actingAs($this->owner);
    $design = app(StudioService::class)->create($this->owner, $this->brand, ['name' => 'Privado', 'document' => StudioDocument::blank(1080, 1080)]);
    $export = DesignExport::create(['user_id' => $this->owner->id, 'brand_id' => $this->brand->id, 'design_id' => $design->id, 'revision' => 1, 'format' => 'png', 'pages' => ['p1'], 'media_ids' => [], 'status' => 'ready', 'disk' => 'local']);
    $export->update(['path' => "studio-exports/{$this->owner->id}/{$export->id}/page-001.png"]);
    Storage::disk('local')->put($export->path, 'imagen');
    $download = fn (User $user) => URL::temporarySignedRoute('studio.exports.download', now()->addMinute(), ['export' => $export->uuid, 'owner' => $user->uuid]);

    $this->get($download($this->owner))->assertOk();
    $this->actingAs($this->stranger);
    $this->get($download($this->stranger))->assertNotFound();
    $this->get(route('studio.exports.download', ['export' => $export->uuid, 'owner' => $this->owner->uuid]))->assertForbidden(); // sin firma
    $this->postJson(route('studio.exports.retry', $export->uuid))->assertNotFound();
    expect($export->fresh()->status)->toBe('ready');
});

it('la copia completa de otra cuenta no se descarga ni con un enlace firmado', function () {
    $export = DataExport::withoutGlobalScopes()->forceCreate(['user_id' => $this->owner->id, 'status' => 'ready', 'path' => 'full-exports/x.zip', 'expires_at' => now()->addDay()]);
    $url = fn (User $user) => URL::temporarySignedRoute('profile.export.download', now()->addMinute(), ['export' => $export->uuid, 'owner' => $user->uuid]);

    $this->actingAs($this->stranger);
    $this->get($url($this->owner))->assertForbidden();
    $this->get($url($this->stranger))->assertNotFound();
});

it('la API no quita colaboradores de una marca ajena', function () {
    $collaborator = BrandCollaborator::query()->create(['brand_id' => $this->brand->id, 'owner_id' => $this->owner->id, 'user_id' => User::factory()->create()->id, 'role' => BrandCollaborator::ROLE_APPROVER]);
    $headers = ['Authorization' => 'Bearer '.$this->mcpKey($this->stranger, ['posts:approve'])];

    foreach ([$this->brand, $this->strangerBrand] as $brand) {
        $this->deleteJson(route('api.collaborators.destroy', [$brand->uuid, $collaborator->uuid]), [], $headers)->assertNotFound();
    }
    expect(BrandCollaborator::query()->whereKey($collaborator->id)->exists())->toBeTrue();
});
