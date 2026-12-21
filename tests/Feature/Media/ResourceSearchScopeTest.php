<?php

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\StudioAsset;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->actingAs($this->user);
    $this->url = "/brands/{$this->brand->uuid}/resources";
    $this->folder = $this->postJson($this->url.'/actions', ['action' => 'create_folder', 'name' => 'Logos'])->json('id');
    $file = function (string $name, ?string $folder) {
        $asset = MediaAsset::factory()->for($this->user)->create(['original_name' => $name]);
        StudioAsset::create(['brand_id' => $this->brand->id, 'media_asset_id' => $asset->id]);
        $this->postJson($this->url.'/actions', ['action' => 'move_media', 'media_id' => $asset->uuid, 'parent_id' => $folder])->assertOk();

        return $asset->uuid;
    };
    $this->root = $file('logo raíz.png', null);
    $this->inside = $file('logo claro.png', $this->folder);
});

test('sin carpeta elegida, buscar o filtrar abarca toda la marca y dice dónde está cada archivo', function (string $scope) {
    foreach (['search=logo', 'kind=image', 'min_size=0', 'unused=1'] as $query) {
        $media = $this->getJson("{$this->url}?scope=$scope&$query")->assertOk()->json('media');
        expect(array_column($media, 'folder_id', 'id'))->toEqual([$this->inside => $this->folder, $this->root => null], $query);
    }
    // Sin filtros, la raíz sigue mostrando solo su contenido.
    expect(array_column($this->getJson("{$this->url}?scope=$scope")->json('media'), 'id'))->toBe([$this->root]);
})->with(['folder', 'picker', 'studio']);

test('con una carpeta elegida, la búsqueda y los filtros se quedan en ella', function (string $scope) {
    foreach (['search=logo', 'kind=image', 'min_size=0'] as $query) {
        expect(array_column($this->getJson("{$this->url}?scope=$scope&folder_id={$this->folder}&$query")->assertOk()->json('media'), 'id'))->toBe([$this->inside], $query);
    }
})->with(['folder', 'picker', 'studio']);

test('recientes ordena por la fecha en que el archivo entró en la marca, también en el gestor', function () {
    $old = MediaAsset::factory()->for($this->user)->create(['created_at' => '2025-01-01']);
    $new = MediaAsset::factory()->for($this->user)->create();
    foreach ([$new, $old] as $asset) {
        $this->postJson($this->url.'/actions', ['action' => 'attach', 'media_id' => $asset->uuid])->assertOk();
    }
    foreach (['folder', 'picker', 'studio'] as $scope) {
        expect(array_column($this->getJson("{$this->url}?scope=$scope")->json('media'), 'id'))->toBe([$old->uuid, $new->uuid, $this->root]);
    }
});

test('un archivo o una carpeta que ya no existen dan un mensaje legible', function () {
    $this->postJson($this->url.'/actions', ['action' => 'move_media', 'media_id' => '01a29a75-0e40-77ae-8e1d-ecb5fb188942', 'parent_id' => null])
        ->assertNotFound()->assertJsonPath('message', 'Este archivo ya no está disponible.');
    $this->getJson($this->url.'?folder_id=01a29a75-0e40-77ae-8e1d-ecb5fb188942')->assertNotFound()->assertJsonPath('message', 'La carpeta no está disponible.');
});
