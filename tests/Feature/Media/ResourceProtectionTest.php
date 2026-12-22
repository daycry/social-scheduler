<?php

use App\Enums\PostStatus;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\PostTemplate;
use App\Models\Site;
use App\Models\SmartLink;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->actingAs($this->user);
    $this->url = "/brands/{$this->brand->uuid}/resources";
    $this->file = function (bool $linked = true) {
        $asset = MediaAsset::factory()->for($this->user)->create();
        if ($linked) {
            StudioAsset::create(['brand_id' => $this->brand->id, 'media_asset_id' => $asset->id]);
        }

        return $asset;
    };
    $this->batch = fn (string $operation, array $files, array $extra = []) => $this->postJson($this->url.'/batch', ['operation' => $operation, 'media_ids' => array_map(fn ($f) => $f->uuid, $files)] + $extra);
    $this->use = [
        'template' => function (MediaAsset $file) {
            $template = PostTemplate::query()->forceCreate(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'name' => 'Lanzamiento', 'targets' => []]);
            DB::table('post_template_media')->insert(['post_template_id' => $template->id, 'media_asset_id' => $file->id, 'position' => 0]);
        },
        'smartlink' => fn (MediaAsset $file) => SmartLink::query()->forceCreate(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'slug' => 'marca', 'title' => 'Enlaces', 'avatar_media_id' => $file->id]),
        'bloque' => function (MediaAsset $file) {
            $link = SmartLink::query()->forceCreate(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'slug' => 'marca', 'title' => 'Enlaces']);
            $link->blocks()->forceCreate(['type' => 'image', 'label' => 'Foto', 'position' => 0, 'media_id' => $file->id]);
        },
        'avatar' => fn (MediaAsset $file) => $this->brand->forceFill(['avatar_media_id' => $file->id])->save(),
        'site' => fn (MediaAsset $file) => Site::query()->forceCreate(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'slug' => 'sitio', 'title' => 'Web', 'draft' => ['pages' => [['blocks' => [['type' => 'image', 'media_id' => $file->uuid]]]]]]),
        'publicado' => fn (MediaAsset $file) => Site::query()->forceCreate(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'slug' => 'sitio', 'title' => 'Web', 'draft' => ['pages' => []], 'published' => ['media' => [$file->uuid]], 'is_published' => true]),
    ];
});

test('un archivo en contenido público no sale como «sin usar» ni se puede borrar o quitar', function (string $case, string $type, string $reason) {
    $file = ($this->file)();
    ($this->use[$case])($file);

    $this->getJson($this->url.'?unused=1')->assertOk()->assertJsonCount(0, 'media');
    $this->getJson("{$this->url}/{$file->uuid}/uses")->assertOk()->assertJsonPath('total', 1)->assertJsonPath('uses.0.type', $type);
    foreach (['delete', 'unlink'] as $operation) {
        expect(($this->batch)($operation, [$file])->assertConflict()->json('results.0.reason'))->toContain($reason);
    }
    expect($file->fresh())->not->toBeNull();
})->with([
    ['template', 'template', 'plantilla de publicación'], ['smartlink', 'smartlink', 'SmartLink'], ['bloque', 'smartlink', 'SmartLink'],
    ['avatar', 'avatar', 'imagen de la marca'], ['site', 'site', 'sitio web'], ['publicado', 'site', 'sitio web'],
]);

test('lo ya publicado no retiene el archivo y lo pendiente sí', function () {
    $post = function (MediaAsset $file, PostStatus $status) {
        $post = Post::factory()->for($this->user)->for($this->brand)->create(['status' => $status]);
        $post->media()->attach($file->id, ['position' => 0]);
        PostTarget::factory()->create(['post_id' => $post->id, 'status' => $status]);

        return $post;
    };
    $done = ($this->file)();
    $pending = ($this->file)();
    $published = $post($done, PostStatus::Published);
    $post($done, PostStatus::Published);
    $post($pending, PostStatus::Published);
    $post($pending, PostStatus::Failed);

    $this->getJson($this->url.'?unused=1')->assertJsonCount(0, 'media');
    $this->getJson("{$this->url}/{$done->uuid}/uses")->assertJsonPath('uses.0.type', 'published')->assertJsonPath('total', 2);
    ($this->batch)('delete', [$done, $pending])->assertOk()->assertJsonPath('results.0.status', 200)->assertJsonPath('results.1.status', 409);
    expect($done->fresh())->toBeNull()->and($published->fresh()->media)->toHaveCount(0)->and($pending->fresh())->not->toBeNull();
});

test('una publicación de la papelera da su propio motivo', function () {
    $file = ($this->file)();
    $post = Post::factory()->for($this->user)->for($this->brand)->create();
    $post->media()->attach($file->id, ['position' => 0]);
    $post->delete();

    $this->getJson("{$this->url}/{$file->uuid}/uses")->assertJsonPath('uses.0.type', 'trash');
    expect(($this->batch)('delete', [$file])->assertConflict()->json('results.0.reason'))->toContain('papelera');
});

test('sin clasificar permite borrar y añadir a la marca en lote', function () {
    [$a, $b, $c] = [($this->file)(false), ($this->file)(false), ($this->file)(false)];
    $folder = $this->postJson($this->url.'/actions', ['action' => 'create_folder', 'name' => 'Exportados'])->assertOk()->json('id');

    ($this->batch)('attach', [$a, $b], ['parent_id' => $folder])->assertOk()->assertJsonPath('succeeded', 2);
    expect(array_column($this->getJson($this->url.'?folder_id='.$folder)->json('media'), 'id'))->toEqualCanonicalizing([$a->uuid, $b->uuid]);
    ($this->batch)('delete', [$c], ['scope' => 'unclassified'])->assertOk();
    expect($c->fresh())->toBeNull();

    // El ámbito no sirve para saltarse el vínculo con una marca ni para tocar archivos ajenos.
    ($this->batch)('delete', [$a], ['scope' => 'unclassified'])->assertNotFound();
    $foreign = MediaAsset::factory()->for(User::factory())->create();
    ($this->batch)('delete', [$foreign], ['scope' => 'unclassified'])->assertNotFound();
    ($this->batch)('attach', [$foreign], ['parent_id' => null])->assertNotFound();
    ($this->batch)('move', [$a], ['scope' => 'unclassified', 'parent_id' => null])->assertUnprocessable();
    expect($a->fresh())->not->toBeNull()->and($foreign->fresh())->not->toBeNull();
});

test('cada uso enlaza a la página donde se cambia y las publicaciones llevan estado y fecha', function () {
    $file = ($this->file)();
    foreach (['template', 'smartlink', 'avatar', 'site'] as $case) {
        ($this->use[$case])($file);
    }
    $post = Post::factory()->for($this->user)->for($this->brand)->create(['status' => PostStatus::Scheduled, 'scheduled_at' => '2026-12-24 10:00:00']);
    $post->media()->attach($file->id, ['position' => 0]);
    $uses = collect($this->getJson("{$this->url}/{$file->uuid}/uses")->assertOk()->json('uses'))->keyBy('type');

    expect($uses['post'])->toMatchArray(['url' => "/posts/{$post->uuid}/edit", 'status' => PostStatus::Scheduled->value, 'date' => '2026-12-24T10:00:00+00:00'])
        ->and($uses['site']['url'])->toBe('/sites/'.Site::query()->value('uuid'))->and($uses['avatar']['url'])->toBe("/brands/{$this->brand->uuid}/edit")
        ->and($uses['smartlink']['url'])->toBe('/smartlinks?brand='.$this->brand->uuid)->and($uses['template']['url'])->toBe("/brands/{$this->brand->uuid}/posts/create");
    foreach ($uses as $use) {
        $this->get($use['url'])->assertOk();
    }
});

test('el árbol cuenta los archivos de cada carpeta y cualquier archivo propio se descarga', function () {
    $folder = $this->postJson($this->url.'/actions', ['action' => 'create_folder', 'name' => 'Logos', 'parent_id' => null])->assertOk()->json('id');
    $file = ($this->file)();
    Storage::disk('local')->put($file->path, 'bytes');
    $this->postJson($this->url.'/actions', ['action' => 'move_media', 'media_id' => $file->uuid, 'parent_id' => $folder])->assertOk();
    $page = $this->getJson($this->url.'?folder_id='.$folder)->assertOk();

    expect($page->json('folders'))->toBe([['id' => $folder, 'name' => 'Logos', 'parent_id' => null, 'files' => 1]])
        ->and($page->json('media.0.created_at'))->toBe($file->created_at->toIso8601String());
    $this->get($page->json('media.0.download_url'))->assertOk()->assertDownload($file->original_name);
    $this->actingAs(User::factory()->create())->get($page->json('media.0.download_url'))->assertNotFound();
});
