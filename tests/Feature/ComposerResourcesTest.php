<?php

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use App\Services\Studio\StudioAssets;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->brand = Brand::factory()->for($this->owner)->create();
    $this->actingAs($this->owner);
    $this->draft = function (Brand $brand, array $media = []) {
        $this->post(route('brands.posts.store', $brand), ['text' => 'Borrador', 'schedule' => false, 'media' => $media])
            ->assertRedirect()->assertSessionHasNoErrors();

        return Post::where('brand_id', $brand->id)->latest('id')->firstOrFail();
    };
});

test('la segunda publicación conserva el orden y distingue los adjuntos disponibles en Recursos al editar', function () {
    Queue::fake();
    $disk = Storage::fake('local');
    config(['filesystems.media' => 'local']);
    $png = UploadedFile::fake()->image('cartel.png')->getContent();
    $registered = $this->postJson(route('media.store'), ['name' => 'cartel.png', 'mime' => 'image/png', 'size' => strlen($png)])->assertCreated();
    $id = $this->call('PUT', $registered->json('upload.url'), [], [], [], [], $png)->assertOk()->json('asset.id');
    MediaAsset::where('uuid', $id)->update(['thumbnail_etag' => hash('sha256', 'póster de prueba')]);
    ($this->draft)($this->brand, [$id]);
    $this->postJson(route('brands.posts.resources.store', $this->brand), ['media_id' => $id])->assertCreated();
    $this->getJson(route('brands.resources.index', [$this->brand, 'scope' => 'studio']))->assertOk()->assertJsonCount(1, 'media')->assertJsonPath('media.0.id', $id);
    $previous = MediaAsset::factory()->for($this->owner)->create();
    $second = ($this->draft)($this->brand, [$previous->uuid]);
    $this->put(route('posts.update', $second), ['schedule' => false, 'media' => [$previous->uuid, $id]])->assertSessionHasNoErrors();
    $this->get(route('posts.edit', $second))->assertInertia(fn (Assert $page) => $page
        ->where('post.media.0.id', $previous->uuid)->where('post.media.1.id', $id)
        ->where('post.media.0.in_resources', false)->where('post.media.1.in_resources', true));
    expect($disk->allFiles())->toHaveCount(1);
    $this->get(route('posts.edit', $second))->assertInertia(fn (Assert $page) => $page
        ->where('post.media.0.thumbnail_url', null)->where('post.media.1.thumbnail_url', "/media/$id/thumbnail"));
});

test('el adjunto conserva la URL de su miniatura al verlo antes y después de elegirlo en Recursos', function (string $source) {
    $disk = Storage::fake('local');
    $jpeg = UploadedFile::fake()->image('mini.jpg', 10, 8)->getContent();
    $asset = MediaAsset::factory()->for($this->owner)->create(['source' => $source, 'thumbnail_etag' => hash('sha256', $jpeg)]);
    $disk->put($asset->thumbnailPath(), $jpeg);
    $url = "/media/{$asset->uuid}/thumbnail";
    $draft = ($this->draft)($this->brand, [$asset->uuid]);
    $this->get(route('posts.edit', $draft))->assertInertia(fn (Assert $page) => $page
        ->where('post.media.0.in_resources', false)->where('post.media.0.thumbnail_url', $url));
    $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    expect($response->getContent())->toBe($jpeg)->and(StudioAsset::count())->toBe(0);
    $headers = ['If-None-Match' => $response->headers->get('ETag')];
    $this->get($url, $headers)->assertStatus(304);
    $this->getJson(route('media.show', $asset))->assertJsonPath('asset.thumbnail_url', $url);
    $this->postJson(route('brands.posts.resources.store', $this->brand), ['media_id' => $asset->uuid])
        ->assertCreated()->assertJsonPath('asset.thumbnail_url', $url);
    $this->getJson(route('brands.resources.index', [$this->brand, 'scope' => 'studio']))->assertJsonPath('media.0.thumbnail_url', $url);
    $this->get(route('posts.edit', $draft))->assertInertia(fn (Assert $page) => $page
        ->where('post.media.0.in_resources', true)->where('post.media.0.thumbnail_url', $url));
    $this->actingAs(User::factory()->create())->get($url, $headers)->assertNotFound();
})->with([MediaAsset::SOURCE_UPLOAD, MediaAsset::SOURCE_URL]);

test('un fallo del vínculo permite guardar y reintentar dos veces con el UUID original', function () {
    $asset = MediaAsset::factory()->for($this->owner)->create();
    $fail = true;
    StudioAsset::creating(function () use (&$fail) {
        if ($fail) {
            $fail = false;
            abort(503);
        }
    });
    $url = route('brands.posts.resources.store', $this->brand);
    $payload = ['media_id' => $asset->uuid];
    $this->postJson($url, $payload)->assertServiceUnavailable();
    $post = ($this->draft)($this->brand, [$asset->uuid]);
    $this->get(route('posts.edit', $post))->assertInertia(fn (Assert $page) => $page->where('post.media.0.in_resources', false));
    $this->postJson($url, $payload)->assertCreated()->assertJsonPath('asset.id', $asset->uuid);
    $this->postJson($url, $payload)->assertCreated()->assertJsonPath('asset.id', $asset->uuid);
    expect(StudioAsset::count())->toBe(1)->and(MediaAsset::count())->toBe(1)->and($post->media()->count())->toBe(1);
});

test('el compositor rechaza recursos exclusivos de otra marca del mismo propietario', function (string $operation) {
    $other = Brand::factory()->for($this->owner)->create();
    $asset = MediaAsset::factory()->for($this->owner)->create();
    $this->postJson(route('studio.assets.store', $other), ['media_id' => $asset->uuid])->assertCreated();
    $this->getJson(route('brands.resources.index', [$this->brand, 'scope' => 'studio']))->assertJsonCount(0, 'media');
    $this->getJson(route('studio.assets.file', [$this->brand, $asset->uuid]))->assertNotFound();
    $draft = ($this->draft)($this->brand);
    if ($operation === 'vincular') {
        $this->postJson(route('brands.posts.resources.store', $this->brand), ['media_id' => $asset->uuid])->assertNotFound();
    } elseif ($operation === 'crear') {
        $this->postJson(route('brands.posts.store', $this->brand), ['schedule' => false, 'media' => [$asset->uuid]])->assertUnprocessable()->assertJsonValidationErrors('media');
    } elseif (in_array($operation, ['destino', 'portada'], true)) {
        $account = SocialAccount::factory()->for($this->owner)->for($this->brand)->create();
        $media = $operation === 'destino' ? ['id' => $asset->uuid] : ['id' => MediaAsset::factory()->for($this->owner)->create()->uuid, 'cover_id' => $asset->uuid];
        $this->putJson(route('posts.update', $draft), ['schedule' => false, 'targets' => [
            ['account_id' => $account->uuid, 'content_type' => 'instagram_image', 'media' => [$media]],
        ]])->assertUnprocessable()->assertJsonValidationErrors($operation === 'portada' ? 'targets.0.media.0.cover_id' : 'targets.0.media');
    } else {
        $this->putJson(route('posts.update', $draft), ['schedule' => false, 'media' => [$asset->uuid]])->assertUnprocessable()->assertJsonValidationErrors('media');
    }
    expect($draft->media()->count())->toBe(0)->and(StudioAsset::count())->toBe(1);
    $this->actingAs(User::factory()->create())->postJson(route('brands.posts.resources.store', $this->brand), ['media_id' => $asset->uuid])->assertNotFound();
    $this->getJson(route('brands.resources.index', [$other, 'scope' => 'studio']))->assertNotFound();
})->with(['vincular', 'adjuntar', 'crear', 'destino', 'portada']);

test('al editar, los adjuntos exclusivos de un destino también indican su disponibilidad en Recursos', function () {
    $draft = ($this->draft)($this->brand);
    $account = SocialAccount::factory()->for($this->owner)->for($this->brand)->create(['network' => 'instagram']);
    $asset = MediaAsset::factory()->for($this->owner)->create();
    $this->postJson(route('brands.posts.resources.store', $this->brand), ['media_id' => $asset->uuid])->assertCreated();
    $this->put(route('posts.update', $draft), ['schedule' => false, 'targets' => [
        ['account_id' => $account->uuid, 'content_type' => 'instagram_image', 'media' => [['id' => $asset->uuid]]],
    ]])->assertSessionHasNoErrors();
    $this->get(route('posts.edit', $draft))->assertInertia(fn (Assert $page) => $page->has('post.media', 0)
        ->where('post.target_media_assets.0.id', $asset->uuid)->where('post.target_media_assets.0.in_resources', true));
});

test('la validación en vivo rechaza el recurso exclusivo salvo al editar su publicación histórica', function () {
    $asset = MediaAsset::factory()->for($this->owner)->create();
    $draft = ($this->draft)($this->brand, [$asset->uuid]);
    $other = Brand::factory()->for($this->owner)->create();
    $this->postJson(route('studio.assets.store', $other), ['media_id' => $asset->uuid])->assertCreated();
    $payload = ['schedule' => false, 'media' => [$asset->uuid]];
    $url = route('brands.posts.validate', $this->brand);
    $this->postJson($url, $payload + ['post_id' => $draft->uuid])->assertOk()->assertExactJson(['errors' => []]);
    $this->putJson(route('posts.update', $draft), $payload)->assertRedirect()->assertSessionHasNoErrors();
    $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('media');
    $unrelated = ($this->draft)($this->brand);
    $this->postJson($url, $payload + ['post_id' => $unrelated->uuid])->assertUnprocessable()->assertJsonValidationErrors('media');
    $this->postJson(route('brands.posts.validate', $other), $payload + ['post_id' => $draft->uuid])->assertNotFound();
});

test('la edición distingue los adjuntos históricos que el compositor puede vincular', function () {
    $assets = MediaAsset::factory()->for($this->owner)->count(2)->create();
    $draft = ($this->draft)($this->brand, $assets->pluck('uuid')->all());
    $other = Brand::factory()->for($this->owner)->create();
    $this->postJson(route('studio.assets.store', $other), ['media_id' => $assets[0]->uuid])->assertCreated();
    $this->get(route('posts.edit', $draft))->assertInertia(fn (Assert $page) => $page
        ->where('post.media.0.linkable', false)->where('post.media.1.linkable', true));
});

test('vincular de nuevo el mismo medio conserva el vínculo original de cada marca', function () {
    $asset = MediaAsset::factory()->for($this->owner)->create();
    $other = Brand::factory()->for($this->owner)->create();
    $studio = app(StudioAssets::class);
    $studio->attach($this->owner, $this->brand, $asset->id);
    $link = StudioAsset::ownedBy($this->owner)->where('brand_id', $this->brand->id)->sole();
    $studio->attach($this->owner, $other, $asset->id);
    $studio->attach($this->owner, $this->brand, $asset->id);

    $links = StudioAsset::ownedBy($this->owner)->where('media_asset_id', $asset->id);
    expect((clone $links)->count())->toBe(2)
        ->and((clone $links)->where('brand_id', $this->brand->id)->sole()->is($link))->toBeTrue()
        ->and($links->where('brand_id', $other->id)->exists())->toBeTrue();
});

test('dos conexiones que vinculan el mismo archivo recuperan el único vínculo confirmado', function () {
    $file = tempnam(sys_get_temp_dir(), 'composer-attach-');
    $config = array_replace(config('database.connections.sqlite'), ['database' => $file, 'journal_mode' => 'WAL']);
    config(['database.connections.attach_first' => $config, 'database.connections.attach_second' => $config]);

    try {
        DB::usingConnection('attach_first', function () {
            $this->artisan('migrate', ['--database' => 'attach_first', '--force' => true])->assertSuccessful();
            $user = User::factory()->create();
            $brand = Brand::factory()->for($user)->create();
            $asset = MediaAsset::factory()->for($user)->create();
            $studio = app(StudioAssets::class);
            $concurrent = null;

            // Intercalar la segunda transacción después de leer el medio y antes de escribir el vínculo de la primera.
            MediaAsset::retrieved(function ($read) use ($studio, $user, $brand, $asset, &$concurrent) {
                if ($read->getConnectionName() === 'attach_first' && $concurrent === null) {
                    $concurrent = DB::usingConnection('attach_second', fn () => $studio->attach($user, $brand, $asset->id));
                }
            });
            $result = $studio->attach($user, $brand, $asset->id);

            expect($result->uuid)->toBe($asset->uuid)->and($concurrent->uuid)->toBe($asset->uuid)
                ->and(StudioAsset::ownedBy($user)->where('brand_id', $brand->id)->sole()->media_asset_id)->toBe($asset->id);
        });
    } finally {
        DB::purge('attach_first');
        DB::purge('attach_second');
        unlink($file);
    }
});

test('un vídeo y su portada históricos se conservan al validar, editar y duplicar entre marcas', function () {
    $reel = MediaAsset::factory()->video()->for($this->owner)->create();
    $cover = MediaAsset::factory()->for($this->owner)->create();
    $account = SocialAccount::factory()->for($this->owner)->for($this->brand)->create(['network' => 'instagram']);
    $payload = ['schedule' => false, 'targets' => [[
        'account_id' => $account->uuid, 'content_type' => 'instagram_reel',
        'media' => [['id' => $reel->uuid, 'cover_id' => $cover->uuid]],
    ]]];
    $this->post(route('brands.posts.store', $this->brand), $payload)->assertSessionHasNoErrors();
    $draft = Post::ownedBy($this->owner)->sole();
    $other = Brand::factory()->for($this->owner)->create();
    $destination = Brand::factory()->for($this->owner)->create();
    SocialAccount::factory()->for($this->owner)->for($destination)->create(['network' => 'instagram']);
    foreach ([$reel, $cover] as $asset) {
        app(StudioAssets::class)->attach($this->owner, $other, $asset->id);
    }

    $this->postJson(route('brands.posts.validate', $this->brand), $payload + ['post_id' => $draft->uuid])->assertOk()->assertExactJson(['errors' => []]);
    $this->put(route('posts.update', $draft), $payload)->assertSessionHasNoErrors();
    $this->post(route('posts.duplicate', $draft), ['brand_id' => $destination->uuid])->assertRedirect()->assertSessionHasNoErrors();
    $copy = Post::ownedBy($this->owner)->where('brand_id', $destination->id)->sole();
    expect($copy->targets()->sole()->media[0])->toMatchArray(['id' => $reel->id, 'cover_id' => $cover->id]);
    expect(StudioAsset::ownedBy($this->owner)->where('brand_id', $destination->id)->pluck('media_asset_id')->all())
        ->toEqualCanonicalizing([$reel->id, $cover->id]);
});
