<?php

use App\Enums\ContentType;
use App\Enums\PostStatus;
use App\Jobs\PublishPostTarget;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\PublishAttempt;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Support\NewNetworksFake;

// Tercera revisión, puntos 4 y 5: la publicación cuya respuesta se perdió se busca hasta la fecha del envío y no se confunde con otra igual.

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    Queue::fake();
    $this->freezeSecond();
    $this->accounts = ['linkedin' => NewNetworksFake::linkedinAccount([], 'page'), 'pinterest' => NewNetworksFake::pinterestAccount()];

    /** Destino cuyo envío, de hace dos días, se quedó sin respuesta. */
    $this->doubtful = function (ContentType $type, array $attributes = [], ?string $text = 'Hola'): PostTarget {
        $account = $this->accounts[$type->network()->value];
        $post = Post::factory()->create(['brand_id' => $account->brand_id, 'user_id' => $account->user_id, 'text' => $text, 'scheduled_at' => now()->subDays(2), 'status' => PostStatus::Scheduled]);
        foreach (range(1, match ($type) {
            ContentType::LinkedInText => 0,
            ContentType::LinkedInCarousel => 2,
            default => 1,
        }) as $position) {
            if ($type !== ContentType::LinkedInText) {
                $post->media()->attach(MediaAsset::factory()->create(['kind' => $type === ContentType::LinkedInVideo ? 'video' : 'image', 'mime' => 'image/jpeg', 'user_id' => $account->user_id])->id, ['position' => $position]);
            }
        }
        $target = PostTarget::factory()->create($attributes + [
            'post_id' => $post->id, 'user_id' => $account->user_id, 'social_account_id' => $account->id, 'network' => $account->network, 'content_type' => $type,
            'options' => $account->network->value === 'pinterest' ? ['pinterest_board_id' => '549755885175'] : [], 'status' => PostStatus::Scheduled,
            'attempts' => 1, 'delivery_uncertain' => true, 'progress' => ['posting' => true, 'create_attempts' => 1],
        ]);
        (new PublishAttempt)->forceFill(['post_target_id' => $target->id, 'user_id' => $account->user_id, 'attempt_no' => 1, 'outcome' => 'transitorio', 'started_at' => now()->subDays(2)])->save();

        return $target;
    };
    $this->share = fn (string $id, ?string $text = 'Hola', array $more = []): array => $more + ['id' => "urn:li:share:$id", 'author' => 'urn:li:organization:777', 'commentary' => (string) $text, 'createdAt' => now()->subDay()->getTimestampMs()];
    $this->pin = fn (string $id, ?string $text = 'Hola', array $more = []): array => $more + ['id' => $id, 'board_id' => '549755885175', 'title' => $text, 'description' => $text, 'created_at' => now()->subDay()->toIso8601String()];
    /** La red, con sus publicaciones de más nueva a más antigua, servidas por páginas. */
    $this->network = function (array $published): void {
        $this->pages = 0;
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake([
            'api.linkedin.com/rest/posts*' => function (Request $r) use ($published) {
                if ($r->method() === 'POST') {
                    return Http::response('', 201, ['x-restli-id' => 'urn:li:share:999']);
                }
                $this->pages++;
                [$start, $count] = [(int) ($r->data()['start'] ?? 0), (int) $r->data()['count']];

                return Http::response(['elements' => array_slice($published, $start, $count), 'paging' => ['links' => $start + $count < count($published) ? [['rel' => 'next', 'href' => '/x']] : []]]);
            },
            'api.pinterest.com/v5/pins*' => function (Request $r) use ($published) {
                if ($r->method() === 'POST') {
                    return Http::response(['id' => '999'], 201);
                }
                $this->pages++;
                [$start, $count] = [(int) ($r->data()['bookmark'] ?? 0), (int) $r->data()['page_size']];

                return Http::response(['items' => array_slice($published, $start, $count), 'bookmark' => $start + $count < count($published) ? (string) ($start + $count) : null]);
            },
        ]);
    };
    $this->publish = function (PostTarget $target): PostTarget {
        app()->call([new PublishPostTarget($target->id), 'handle']);

        return $target->fresh();
    };
    $this->created = fn (): int => Http::recorded(fn (Request $r) => $r->method() === 'POST')->count();
});

$networks = ['linkedin' => [ContentType::LinkedInText, 'share', 'urn:li:share:7'], 'pinterest' => [ContentType::PinterestPin, 'pin', '7']];

test('la publicación perdida se encuentra aunque haya muchas más nuevas', function (ContentType $type, string $make, string $id) {
    $target = ($this->doubtful)($type);
    ($this->network)([...array_map(fn (int $i) => ($this->$make)("10$i", "Otra $i"), range(1, 230)), ($this->$make)('7')]);

    expect(($this->publish)($target)->external_id)->toBe($id)->and($this->pages)->toBe(3)->and(($this->created)())->toBe(0);
})->with($networks);

test('la búsqueda acaba al llegar a la fecha del envío', function (ContentType $type, string $make) {
    $target = ($this->doubtful)($type);
    $old = $make === 'pin' ? ['created_at' => now()->subDays(3)->toIso8601String()] : ['createdAt' => now()->subDays(3)->getTimestampMs()];
    ($this->network)(array_map(fn (int $i) => ($this->$make)("10$i", 'Hola', $old), range(1, 400)));

    expect(($this->publish)($target)->external_id)->toEndWith('999')->and($this->pages)->toBe(1)->and(($this->created)())->toBe(1);
})->with($networks);

test('si no se llega a la fecha del envío no se publica: decide el usuario', function (ContentType $type, string $make) {
    $target = ($this->doubtful)($type);
    ($this->network)(array_map(fn (int $i) => ($this->$make)("10$i", "Otra $i"), range(1, 2000)));

    $target = ($this->publish)($target);

    expect($target->error_code)->toBe('no_verificable')->and($target->mayBePublished())->toBeTrue()->and($this->pages)->toBe(5)->and(($this->created)())->toBe(0);
})->with($networks);

test('la publicación de otro destino no se toma por la perdida', function (ContentType $type, string $make, string $id) {
    ($this->doubtful)($type, ['status' => PostStatus::Published, 'external_id' => $id]);
    $target = ($this->doubtful)($type);
    ($this->network)([($this->$make)('7')]);
    expect(($this->publish)($target)->external_id)->toEndWith('999');

    $another = ($this->doubtful)($type);
    ($this->network)([($this->$make)('7'), ($this->$make)('8')]);
    expect(($this->publish)($another)->external_id)->toEndWith('8');
})->with($networks);

test('en LinkedIn el archivo identifica la publicación', function (ContentType $type, array $assets, array $content, ?string $text, string $expected) {
    $target = ($this->doubtful)($type, ['progress' => ['assets' => $assets, 'posting' => true, 'create_attempts' => 1]], $text);
    ($this->network)([($this->share)('7', $text, ['content' => $content])]);

    expect(($this->publish)($target)->external_id)->toBe($expected);
})->with([
    'otro vídeo' => [ContentType::LinkedInVideo, ['urn:li:video:V1'], ['media' => ['id' => 'urn:li:video:V9']], 'Hola', 'urn:li:share:999'],
    'otro vídeo, sin texto' => [ContentType::LinkedInVideo, ['urn:li:video:V1'], ['media' => ['id' => 'urn:li:video:V9']], null, 'urn:li:share:999'],
    'el mismo vídeo, sin texto' => [ContentType::LinkedInVideo, ['urn:li:video:V1'], ['media' => ['id' => 'urn:li:video:V1']], null, 'urn:li:share:7'],
    'las mismas imágenes' => [ContentType::LinkedInCarousel, ['urn:li:image:A', 'urn:li:image:B'], ['multiImage' => ['images' => [['id' => 'urn:li:image:A'], ['id' => 'urn:li:image:B']]]], null, 'urn:li:share:7'],
    'una con imagen y el mismo texto' => [ContentType::LinkedInText, [], ['media' => ['id' => 'urn:li:image:A']], 'Hola', 'urn:li:share:999'],
    'sin datos del archivo decide el texto' => [ContentType::LinkedInVideo, ['urn:li:video:V1'], [], 'Hola', 'urn:li:share:7'],
]);

test('sin texto ni archivo que comparar no se da por publicada ni se repite', function (ContentType $type, string $make, array $progress) {
    $target = ($this->doubtful)($type, ['progress' => $progress + ['posting' => true, 'create_attempts' => 1]], null);
    ($this->network)([($this->$make)('7', null)]);

    $target = ($this->publish)($target);

    expect($target->error_code)->toBe('no_verificable')->and($target->external_id)->toBeNull()->and(($this->created)())->toBe(0);
})->with([
    'linkedin' => [ContentType::LinkedInVideo, 'share', ['assets' => ['urn:li:video:V1']]],
    'pinterest' => [ContentType::PinterestPin, 'pin', []],
]);
