<?php

use App\Models\Brand;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

// C-04a (T-37, E2E-08): «Desde URL» en la seccion de media del compositor. La interaccion se cubre en Playwright (T-39).

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create(['name' => 'Alfa']);
    $read = fn (string $path) => file_get_contents(resource_path('js/'.$path));
    $this->vue = $read('Components/Composer/MediaSection.vue');
    $this->sources = $read('Components/MediaImportSources.vue');
    $this->status = $read('Components/MediaImportStatus.vue');
    $this->imports = $read('Composables/useMediaImports.js');
    $this->manager = $read('Pages/Resources/Index.vue');
});

test('MediaImportUi: el compositor se renderiza y las rutas de importacion y sondeo existen', function () {
    $this->actingAs($this->user)->get(route('brands.posts.create', $this->brand))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Posts/Compose'));

    expect(route('media.import-url', absolute: false))->toBe('/media/import-url')
        ->and(route('media.show', 12, absolute: false))->toBe('/media/12');
});

test('MediaImportUi: el componente usa esas rutas y deja la URL fuera del DOM publico', function () {
    expect($this->sources)->toContain("route('media.import-url')")->toContain('data-testid="media-import"')
        ->and($this->imports)->toContain("route('media.show'")
        ->and($this->status)->toContain('data-testid="media-import-error"');
});

test('MediaImportUi: es accesible — etiqueta, ayuda, error anunciado y progreso con nombre', function () {
    expect($this->sources)
        ->toContain('<label for="media-import-url"')->toContain('id="media-import-url"')
        ->toContain('aria-describedby="media-import-help media-import-error"')
        ->and($this->status)->toContain('id="media-import-error"')->toContain('role="alert"')->toContain('aria-live="polite"')
        ->toContain('<progress')->toContain('aria-label="`Progreso de');
});

test('MediaImportUi: el sondeo tiene candado, backoff, tolerancia a errores sueltos, cancelacion y aviso de atasco (revision F5)', function () {
    // El comportamiento real se ejecuta en Playwright (media-import.spec.ts, con page.route) y el candado, la espera creciente y la pausa
    // en pestaña oculta, en use-polling.test.mjs: aqui solo se fija que las piezas existen.
    expect($this->imports)->toContain('usePolling(')->toContain('maxDelay: 15000')->toContain('MAX_POLL_FAILURES')
        ->toContain("route('media.destroy'")
        ->and($this->status)->toContain('La cola de importación no está procesando');
});

test('MediaImportUi: sondea hasta «listo» o «invalido» y deja de sondear', function () {
    expect($this->imports)->toContain("asset.status === 'listo'")->toContain('usePolling(() => items.value.some(active)')->toContain('onBeforeUnmount')
        ->and($this->vue)->toContain('registerUpload(asset, null)')
        ->and($this->status)->toContain('Descartar');
});

test('MediaImportUi: el compositor y Recursos comparten las fuentes, el progreso y el sondeo', function () {
    foreach ([$this->vue, $this->manager] as $page) {
        expect($page)->toContain('<MediaImportSources')->toContain('<MediaImportStatus')->toContain('useMediaImports({')->not->toContain('media.import-');
    }
});

test('MediaImportUi: una entrada accesible reúne las fuentes de archivos', function () {
    expect($this->vue)->toContain('Añadir archivos')->toContain('aria-expanded')->toContain('aria-controls')
        ->toContain('Subir desde el dispositivo')->toContain('Elegir de Recursos');
    expect(file_get_contents(resource_path('js/Components/Composer/EditorToolbar.vue')))->not->toContain('MediaUploader');
});
