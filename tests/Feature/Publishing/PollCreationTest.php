<?php

use App\Connectors\Data\PublishRequest;
use App\Enums\ContentType;
use App\Enums\PostStatus;
use App\Jobs\PollPublishStatus;
use App\Jobs\PublishPostTarget;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NewNetworksFake;

// Segunda revisión, puntos 1 a 3: hay redes que crean la publicación dentro del sondeo. Dos sondeos a la vez no la crean dos veces (tampoco
// si se pierde la caché), nada que no se haya enviado se da por publicado y un fallo al crearla se reintenta como el de una publicación.

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    Queue::fake();
    Storage::fake('local');
    Storage::disk('local')->put('m/v.mp4', 'AAAABBBBCCCC');
    config(['publishing.backoff_seconds' => [60, 300, 900], 'publishing.max_attempts' => 4]);

    /** Destino `procesando` con lo que dejó guardado la pasada anterior. */
    $this->processing = function (SocialAccount $account, ContentType $type, string $reference, ?array $progress = null, array $options = [], ?string $text = 'Hola'): void {
        $post = Post::factory()->create(['brand_id' => $account->brand_id, 'user_id' => $account->user_id, 'text' => $text, 'scheduled_at' => now()->subMinutes(5), 'status' => PostStatus::Publishing]);
        $kind = $type === ContentType::InstagramCarousel ? ['kind' => 'image', 'mime' => 'image/jpeg'] : ['kind' => 'video', 'mime' => 'video/mp4'];
        foreach (range(0, $type === ContentType::InstagramCarousel ? 1 : 0) as $position) {
            $post->media()->attach(MediaAsset::factory()->create($kind + ['user_id' => $account->user_id, 'disk' => 'local', 'path' => $position === 0 ? 'm/v.mp4' : "m/$position.jpg", 'size' => 12])->id, ['position' => $position]);
        }
        $this->target = PostTarget::factory()->create([
            'post_id' => $post->id, 'user_id' => $account->user_id, 'social_account_id' => $account->id, 'network' => $account->network, 'content_type' => $type, 'options' => $options,
            'status' => PostStatus::Processing, 'external_reference' => $reference, 'progress' => $progress, 'attempts' => 1, 'started_at' => now(), 'next_attempt_at' => now(),
        ]);
    };
    $this->linkedin = function (bool $page = true, ?array $progress = ['assets' => ['urn:li:video:V1']], ?string $text = 'Hola'): void {
        $account = NewNetworksFake::linkedinAccount($page ? [] : ['scopes' => ['w_member_social']], $page ? 'page' : 'profile');
        ($this->processing)($account, ContentType::LinkedInVideo, 'urn:li:video:V1', $progress, text: $text);
    };
    $this->pinterest = fn (?array $progress = null) => ($this->processing)(NewNetworksFake::pinterestAccount(), ContentType::PinterestVideo, '8001', $progress, ['pinterest_board_id' => '549755885175']);
    $this->poll = function (): PostTarget {
        app()->call([new PollPublishStatus($this->target->id), 'handle']);

        return $this->target->fresh();
    };
    /** El otro worker, una sola vez y mientras este espera la respuesta. Con `$cacheLost`, sin el cerrojo de la caché. */
    $this->other = function (bool $cacheLost): void {
        if (! ($this->nested ?? false)) {
            $this->nested = true;
            if ($cacheLost) {
                Cache::lock('poll-publish-status:'.$this->target->id)->forceRelease();
            }
            $this->during = ($this->poll)();
        }
    };
    $this->sent = fn (string $method, string $path): int => Http::recorded(fn (Request $r) => $r->method() === $method && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), $path))->count();

    $this->linkedinApi = function (Closure $create, ?Closure $search = null): void {
        Http::fake(['api.linkedin.com/rest/posts*' => fn (Request $r) => $r->method() === 'POST' ? $create() : ($search ? $search() : Http::response(['elements' => []]))]);
    };
    $this->pinterestApi = function (Closure $create, array $pins = []): void {
        Http::fake([
            'api.pinterest.com/v5/media/8001' => Http::response(['status' => 'succeeded']),
            'api.pinterest.com/v5/pins*' => fn (Request $r) => $r->method() === 'POST' ? $create() : Http::response(['items' => $pins]),
        ]);
    };
});

test('dos sondeos a la vez crean una sola publicación en LinkedIn', function (bool $page, bool $cacheLost) {
    ($this->linkedin)($page);
    ($this->linkedinApi)(function () use ($cacheLost) {
        ($this->other)($cacheLost);

        return Http::response('', 201, ['x-restli-id' => 'urn:li:share:901']);
    });

    $target = ($this->poll)();

    expect($this->during->status)->toBe(PostStatus::Processing)
        ->and($target->status)->toBe(PostStatus::Published)->and($target->external_id)->toBe('urn:li:share:901')
        ->and(($this->sent)('POST', '/rest/posts'))->toBe(1);
    Notification::assertNothingSent();
})->with(['página' => true, 'perfil sin lectura' => false])->with(['con cerrojo' => false, 'sin caché' => true]);

test('dos sondeos a la vez crean un solo pin', function (bool $cacheLost) {
    ($this->pinterest)();
    ($this->pinterestApi)(function () use ($cacheLost) {
        ($this->other)($cacheLost);

        return Http::response(['id' => '9004'], 201);
    });

    $target = ($this->poll)();

    expect($this->during->status)->toBe(PostStatus::Processing)
        ->and($target->status)->toBe(PostStatus::Published)->and($target->external_id)->toBe('9004')
        ->and(($this->sent)('POST', '/v5/pins'))->toBe(1);
    Notification::assertNothingSent();
})->with(['con cerrojo' => false, 'sin caché' => true]);

test('si dos sondeos sin caché buscan a la vez tras un fallo, solo uno repite la creación', function () {
    ($this->linkedin)(progress: ['assets' => ['urn:li:video:V1'], 'posting' => true, 'create_attempts' => 1]);
    ($this->linkedinApi)(fn () => Http::response('', 201, ['x-restli-id' => 'urn:li:share:902']), function () {
        ($this->other)(true);

        return Http::response(['elements' => []]);
    });

    $target = ($this->poll)();

    expect($this->during->status)->toBe(PostStatus::Published)->and($target->status)->toBe(PostStatus::Published)
        ->and(($this->sent)('POST', '/rest/posts'))->toBe(1);
    Notification::assertNothingSent();
});

test('un sondeo que coincide con otro no cierra dos veces la subida', function () {
    ($this->linkedin)(progress: ['phase' => 'uploading', 'linkedin_upload' => [
        'video' => 'urn:li:video:V1', 'token' => 'T', 'size' => 12, 'expires_at' => null, 'restarts' => 0, 'cover_url' => null, 'parts' => [], 'etags' => ['e1'],
    ]]);
    Http::fake(['api.linkedin.com/rest/videos?action=finalizeUpload' => function () {
        ($this->other)(false);

        return Http::response('', 200);
    }]);

    expect(($this->poll)()->progress)->toBe(['assets' => ['urn:li:video:V1']])->and(($this->sent)('POST', '/rest/videos'))->toBe(1);
});

test('dos sondeos sin caché que montan el mismo carrusel publican un solo contenedor', function () {
    $user = User::factory()->create();
    $account = SocialAccount::factory()->for($user)->create(['brand_id' => Brand::factory()->for($user)->create()->id, 'network' => 'instagram', 'external_id' => '17841']);
    ($this->processing)($account, ContentType::InstagramCarousel, 'carousel', ['children' => ['c1', 'c2'], 'ready' => ['c1', 'c2']]);
    $parents = 0;
    Http::fake(function (Request $r) use (&$parents) {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        if (str_ends_with($path, '/17841/media')) {
            $id = 'p'.++$parents;
            ($this->other)(true);

            return Http::response(['id' => $id]);
        }

        return Http::response(str_ends_with($path, '/media_publish') ? ['id' => '18300'] : ['status_code' => 'FINISHED']);
    });

    expect(($this->poll)()->status)->toBe(PostStatus::Published)->and(($this->sent)('POST', '/media_publish'))->toBe(1);
    Notification::assertNothingSent();
});

test('dos sondeos sin caché que reabren la misma subida caducada de TikTok suben un solo vídeo', function () {
    $user = User::factory()->create();
    $account = SocialAccount::factory()->for($user)->create(['brand_id' => Brand::factory()->for($user)->create()->id, 'network' => 'tiktok', 'external_id' => 'OPEN1']);
    ($this->processing)($account, ContentType::TikTokVideo, 'v_old', [
        'phase' => 'uploading', 'upload_url' => 'https://open-upload.tiktokapis.com/video/?upload_id=U0', 'upload_url_at' => now()->subMinutes(56)->timestamp, 'restarts' => 0, 'chunk_size' => 12, 'chunk_count' => 1, 'next' => 0, 'size' => 12,
    ]);
    $opened = 0;
    Http::fake([
        '*/inbox/video/init/' => function () use (&$opened) {
            $n = ++$opened;
            ($this->other)(true);

            return Http::response(['data' => ['publish_id' => "v_$n", 'upload_url' => "https://open-upload.tiktokapis.com/video/?upload_id=U$n"], 'error' => ['code' => 'ok', 'message' => '']]);
        },
        'open-upload.tiktokapis.com/*' => Http::response('', 201),
    ]);

    $target = ($this->poll)();

    expect($target->external_reference)->toBe('v_2')->and($target->progress['phase'])->toBe('processing')
        ->and(Http::recorded(fn (Request $r) => $r->method() === 'PUT')->count())->toBe(1);
});

test('la reserva de una creación dura más que cualquier trabajo que publique', function () {
    expect(PublishRequest::CREATION_LEASE)->toBeGreaterThan((new PollPublishStatus(1))->timeout)
        ->toBeGreaterThan((new PublishPostTarget(1))->timeout);
});

test('otra publicación igual no hace pasar por publicado un vídeo que no se ha enviado', function (?string $text) {
    ($this->linkedin)(text: $text);
    ($this->linkedinApi)(fn () => Http::response('', 201, ['x-restli-id' => 'urn:li:share:222']), fn () => Http::response(['elements' => [
        ['id' => 'urn:li:ugcPost:111', 'author' => 'urn:li:organization:777', 'commentary' => (string) $text, 'createdAt' => now()->subMinutes(2)->getTimestampMs()],
    ]]));

    expect(($this->poll)()->external_id)->toBe('urn:li:share:222')->and(($this->sent)('POST', '/rest/posts'))->toBe(1);
})->with(['mismo texto' => 'Hola', 'sin texto' => null]);

test('un reintento tras fallar la subida tampoco toma por suya otra publicación igual', function () {
    ($this->linkedin)(progress: null);
    // El primer intento falló antes de crear nada; «Hola» ya la publicó otro destino de la misma página.
    $this->target->forceFill(['status' => PostStatus::Scheduled, 'external_reference' => null, 'attempts' => 1, 'delivery_uncertain' => true])->save();
    ($this->linkedinApi)(fn () => Http::response('', 201, ['x-restli-id' => 'urn:li:ugcPost:900']), fn () => Http::response(['elements' => [
        ['id' => 'urn:li:ugcPost:111', 'author' => $this->target->account->external_id, 'commentary' => 'Hola', 'createdAt' => now()->getTimestamp() * 1000],
    ]]));
    Http::fake(['*' => Http::response([], 503)]);

    app()->call([new PublishPostTarget($this->target->id), 'handle']);

    expect($this->target->fresh())->external_id->toBeNull()->status->not->toBe(PostStatus::Published)
        ->and(($this->sent)('GET', '/rest/posts'))->toBe(0);
});

test('otro pin igual no hace pasar por publicado un vídeo que no se ha enviado', function () {
    ($this->pinterest)();
    ($this->pinterestApi)(fn () => Http::response(['id' => '9004'], 201), [
        ['id' => '111', 'board_id' => '549755885175', 'title' => 'Hola', 'description' => 'Hola', 'created_at' => now()->subMinutes(2)->toIso8601String()],
    ]);

    expect(($this->poll)()->external_id)->toBe('9004')->and(($this->sent)('POST', '/v5/pins'))->toBe(1);
});

test('una creación que pudo llegar se busca antes de repetirla', function () {
    ($this->linkedin)(progress: ['assets' => ['urn:li:video:V1'], 'posting' => true, 'create_attempts' => 1]);
    ($this->linkedinApi)(fn () => Http::response('', 500), fn () => Http::response(['elements' => [
        ['id' => 'urn:li:share:901', 'author' => 'urn:li:organization:777', 'commentary' => 'Hola', 'createdAt' => now()->getTimestampMs()],
    ]]));

    expect(($this->poll)()->external_id)->toBe('urn:li:share:901')->and(($this->sent)('POST', '/rest/posts'))->toBe(0);
});

test('una publicación con etiquetas se reconoce aunque LinkedIn las devuelva en su formato', function () {
    ($this->linkedin)(progress: ['assets' => ['urn:li:video:V1'], 'posting' => true, 'create_attempts' => 1], text: 'Hola #café (nuevo) y #té');
    ($this->linkedinApi)(fn () => Http::response('', 201, ['x-restli-id' => 'urn:li:share:222']), fn () => Http::response(['elements' => [
        ['id' => 'urn:li:share:901', 'author' => 'urn:li:organization:777', 'commentary' => 'Hola {hashtag|\\#|café} \\(nuevo\\) y {hashtag|\\#|té}', 'createdAt' => now()->getTimestampMs()],
    ]]));

    expect(($this->poll)()->external_id)->toBe('urn:li:share:901')->and(($this->sent)('POST', '/rest/posts'))->toBe(0);
});

test('si LinkedIn ya dio el identificador, el sondeo no vuelve a crear la publicación', function () {
    ($this->linkedin)();
    $this->target->forceFill(['external_reference' => 'urn:li:share:901'])->save();
    ($this->linkedinApi)(fn () => Http::response('', 201, ['x-restli-id' => 'urn:li:share:902']));

    expect(($this->poll)()->external_id)->toBe('urn:li:share:901')->and(($this->sent)('POST', '/rest/posts'))->toBe(0);
});

test('un pin cuya respuesta se perdió se busca antes de repetirlo', function () {
    ($this->pinterest)(['posting' => true, 'create_attempts' => 1]);
    ($this->pinterestApi)(fn () => Http::response(['id' => '9005'], 201), [
        ['id' => '9004', 'board_id' => '549755885175', 'title' => 'Hola', 'description' => 'Hola', 'created_at' => now()->toIso8601String()],
    ]);

    expect(($this->poll)()->external_id)->toBe('9004')->and(($this->sent)('POST', '/v5/pins'))->toBe(0);
});

test('un fallo al crear durante el sondeo se reintenta con la espera y el tope de una publicación', function (string $network) {
    $this->freezeSecond();
    ($this->$network)();
    ($this->{$network.'Api'})(fn () => Http::response(['message' => 'x'], 504));
    $path = $network === 'linkedin' ? '/rest/posts' : '/v5/pins';

    foreach ([60, 300, 900] as $i => $seconds) {
        $target = ($this->poll)();
        expect($target->status)->toBe(PostStatus::Processing)->and($target->error_code)->toBe($network.'_no_disponible')->and($target->delivery_uncertain)->toBeTrue()
            ->and((int) now()->diffInSeconds($target->next_attempt_at, true))->toBe($seconds);
        ($this->poll)(); // un sondeo repetido no se salta la espera
        expect(($this->sent)('POST', $path))->toBe($i + 1);
        $this->travelTo($target->next_attempt_at->copy());
    }

    $target = ($this->poll)();
    expect($target->status)->toBe(PostStatus::Failed)->and($target->error_code)->toBe('reintentos_agotados')->and($target->error_message)->toContain('4 intentos')
        ->and($target->mayBePublished())->toBeTrue()->and(($this->sent)('POST', $path))->toBe(4);
})->with(['linkedin', 'pinterest']);

test('un fallo del sondeo que no es de la creación no gasta intentos ni deja dudas', function () {
    ($this->pinterest)();
    Http::fake(['api.pinterest.com/v5/media/8001' => Http::response(['message' => 'x'], 503)]);

    $target = ($this->poll)();

    expect($target->status)->toBe(PostStatus::Processing)->and($target->error_code)->toBeNull()->and($target->delivery_uncertain)->toBeFalse()->and($target->progress)->toBeNull();
});

test('un límite de ritmo al crear durante el sondeo espera sin contar como intento ni como enviado', function () {
    ($this->pinterest)();
    ($this->pinterestApi)(fn () => Http::response(['message' => 'x'], 429));

    $target = ($this->poll)();

    expect($target->status)->toBe(PostStatus::Processing)->and($target->error_code)->toBe('cuota')->and($target->delivery_uncertain)->toBeFalse()->and($target->progress)->toBeNull();
});

test('si el sondeo no puede comprobar un envío anterior, el destino queda con la duda', function () {
    ($this->linkedin)(false, ['assets' => ['urn:li:video:V1'], 'posting' => true, 'create_attempts' => 1]);
    ($this->linkedinApi)(fn () => Http::response('', 500));

    $target = ($this->poll)();

    expect($target->status)->toBe(PostStatus::Failed)->and($target->error_code)->toBe('no_verificable')->and($target->delivery_uncertain)->toBeTrue()
        ->and(($this->sent)('POST', '/rest/posts'))->toBe(0);
});

test('si el worker murió creando y la cuenta se desconecta, el usuario puede dar el destino por publicado', function () {
    ($this->linkedin)(progress: ['assets' => ['urn:li:video:V1'], 'posting' => true, 'create_attempts' => 1, 'creating_until' => now()->subSecond()->timestamp]);
    $this->target->account->forceFill(['status' => SocialAccount::STATUS_DISCONNECTED])->save();

    $target = ($this->poll)();

    expect($target->status)->toBe(PostStatus::Failed)->and($target->error_code)->toBe('cuenta_no_disponible')->and($target->mayBePublished())->toBeTrue();
});

test('si el worker muere en cada sondeo mientras crea, se para en el máximo de envíos y antes de fallar comprueba', function (string $network, bool $found) {
    ($this->$network)();
    $path = $network === 'linkedin' ? '/rest/posts' : '/v5/pins';
    $creations = 0;
    $dies = function () use (&$creations) {
        $creations++;
        throw new RuntimeException('worker muerto');
    };
    ($this->{$network.'Api'})($dies);
    for ($i = 0; $i < 20 && $creations < 4; $i++) {
        ($this->poll)();
        $this->travel(1)->minutes();
    }
    $this->travel(2)->minutes(); // vence la reserva del último envío
    if ($found) {
        Http::swap(new HttpFactory);
        $network === 'linkedin'
            ? ($this->linkedinApi)($dies, fn () => Http::response(['elements' => [['id' => 'urn:li:share:901', 'author' => 'urn:li:organization:777', 'commentary' => 'Hola', 'createdAt' => now()->getTimestampMs()]]]))
            : ($this->pinterestApi)($dies, [['id' => '9004', 'board_id' => '549755885175', 'title' => 'Hola', 'description' => 'Hola', 'created_at' => now()->toIso8601String()]]);
    }

    $target = ($this->poll)();

    expect($creations)->toBe(4)->and($target->status)->toBe($found ? PostStatus::Published : PostStatus::Failed)
        ->and($target->error_code)->toBe($found ? null : 'reintentos_agotados')->and($target->mayBePublished())->toBe(! $found);
})->with(['linkedin', 'pinterest'])->with(['no aparece' => false, 'aparece' => true]);
