<?php

use App\Enums\ContentType;
use App\Enums\PostStatus;
use App\Jobs\PollPublishStatus;
use App\Jobs\PublishPostTarget;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostTarget;
use App\Services\Posts\PostScheduling;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NewNetworksFake;

// BE-03: el vídeo de LinkedIn se sube por partes en varias pasadas; cada parte aceptada queda guardada y no se repite.

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    Queue::fake();
    Storage::fake('local');
    Storage::disk('local')->put('m/v.mp4', 'AAAABBBBCCCC');
    config(['social.linkedin.upload_budget_seconds' => 0]); // una parte por pasada

    $this->account = NewNetworksFake::linkedinAccount(['scopes' => ['w_member_social'], 'refresh_token' => 'LI-R1']);
    $asset = MediaAsset::factory()->create(['user_id' => $this->account->user_id, 'kind' => 'video', 'mime' => 'video/mp4', 'disk' => 'local', 'path' => 'm/v.mp4', 'size' => 12]);
    $post = Post::factory()->create(['brand_id' => $this->account->brand_id, 'user_id' => $this->account->user_id, 'text' => 'Hola', 'scheduled_at' => now()->subMinute(), 'status' => PostStatus::Scheduled]);
    $post->media()->attach($asset->id, ['position' => 0]);
    $this->target = PostTarget::factory()->create([
        'post_id' => $post->id, 'user_id' => $this->account->user_id, 'social_account_id' => $this->account->id, 'network' => 'linkedin', 'content_type' => ContentType::LinkedInVideo,
    ]);

    $this->publish = function (): PostTarget {
        app()->call([new PublishPostTarget($this->target->id), 'handle']);

        return $this->target->fresh();
    };
    $this->poll = function (): PostTarget {
        app()->call([new PollPublishStatus($this->target->id), 'handle']);

        return $this->target->fresh();
    };
    // Las tres partes y el cierre, una llamada por pasada.
    $this->upload = function (): PostTarget {
        ($this->publish)();
        ($this->poll)();
        ($this->poll)();

        return ($this->poll)();
    };
    $this->count = fn (string $needle): int => Http::recorded(fn (Request $r) => str_contains($r->url(), $needle))->count();
});

function liSession(string $video = 'V1', array $extra = []): array
{
    $parts = array_map(fn (int $i) => ['uploadUrl' => "https://www.linkedin.com/dms-uploads/$video-p$i", 'firstByte' => $i * 4, 'lastByte' => $i * 4 + 3], [0, 1, 2]);

    return ['value' => ['video' => "urn:li:video:$video", 'uploadToken' => "TOK-$video", 'uploadInstructions' => $parts] + $extra];
}

function liVideoFake(array $overrides = []): void
{
    Http::fake($overrides + [
        'api.linkedin.com/rest/videos?action=initializeUpload' => Http::sequence()->push(liSession())->push(liSession('V2')),
        'api.linkedin.com/rest/videos?action=finalizeUpload' => Http::response('', 200),
        'www.linkedin.com/dms-uploads/*' => fn (Request $r) => Http::response('', 200, ['ETag' => '"etag-'.substr($r->url(), -2).'"']),
        'api.linkedin.com/rest/posts' => Http::response('', 201, ['x-restli-id' => 'urn:li:share:901']),
    ]);
}

test('una subida que no cabe en una pasada continúa en la siguiente sin repetir partes', function () {
    liVideoFake();

    $target = ($this->publish)();
    expect($target->status)->toBe(PostStatus::Processing)->and($target->progress['phase'])->toBe('uploading')
        ->and($target->external_reference)->toBe('urn:li:video:V1');
    Queue::assertPushedOn(config('queue.map.uploads'), PollPublishStatus::class);

    ($this->poll)();
    expect(($this->poll)()->progress['linkedin_upload']['parts'])->toBe([])->and(($this->count)('finalizeUpload'))->toBe(0);
    $target = ($this->poll)();
    // La subida ya está cerrada: el plazo de procesado empieza aquí y la siguiente pasada crea la publicación.
    expect($target->status)->toBe(PostStatus::Processing)->and($target->progress)->toBe(['assets' => ['urn:li:video:V1']])
        ->and(($this->count)('/rest/posts'))->toBe(0);

    $target = ($this->poll)();
    expect($target->status)->toBe(PostStatus::Published)->and($target->external_id)->toBe('urn:li:share:901');

    foreach (['V1-p0' => 'AAAA', 'V1-p1' => 'BBBB', 'V1-p2' => 'CCCC'] as $part => $bytes) {
        expect(($this->count)($part))->toBe(1);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), $part) && $r->body() === $bytes);
    }
    expect(($this->count)('initializeUpload'))->toBe(1)->and(($this->count)('/rest/posts'))->toBe(1);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'finalizeUpload') && $r['finalizeUploadRequest'] === ['video' => 'urn:li:video:V1', 'uploadToken' => 'TOK-V1', 'uploadedPartIds' => ['etag-p0', 'etag-p1', 'etag-p2']]);
});

test('un corte a mitad de la primera pasada conserva las partes ya aceptadas', function () {
    config(['social.linkedin.upload_budget_seconds' => 80]);
    liVideoFake(['www.linkedin.com/dms-uploads/V1-p1' => Http::sequence()->push('', 503)->push('', 200, ['ETag' => '"etag-p1"'])]);

    $target = ($this->publish)();
    expect($target->status)->toBe(PostStatus::Scheduled)->and($target->error_code)->toBe('linkedin_no_disponible');

    $this->travelTo($target->next_attempt_at->copy()->addSecond());
    expect(($this->publish)()->status)->toBe(PostStatus::Published)
        ->and(($this->count)('V1-p0'))->toBe(1)->and(($this->count)('initializeUpload'))->toBe(1);
});

test('la portada se sube una sola vez aunque la subida ocupe varias pasadas', function () {
    Storage::disk('local')->put('m/c.jpg', 'PORTADA');
    $cover = MediaAsset::factory()->create(['user_id' => $this->account->user_id, 'kind' => 'image', 'mime' => 'image/jpeg', 'disk' => 'local', 'path' => 'm/c.jpg']);
    $this->target->forceFill(['media' => [['id' => $this->target->post->media()->value('media_assets.id'), 'cover_id' => $cover->id]]])->save();
    liVideoFake(['api.linkedin.com/rest/videos?action=initializeUpload' => Http::response(liSession(extra: ['thumbnailUploadUrl' => 'https://www.linkedin.com/dms-uploads/cover']))]);

    ($this->upload)();

    expect(($this->poll)()->status)->toBe(PostStatus::Published)->and(($this->count)('dms-uploads/cover'))->toBe(1);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/cover') && $r->body() === 'PORTADA' && $r->header('media-type-family') === ['STILLIMAGE']);
});

test('si las direcciones de subida caducan se empieza otra subida una vez y después se avisa', function () {
    liVideoFake(['api.linkedin.com/rest/videos?action=initializeUpload' => Http::sequence()
        ->push(liSession('V1', ['uploadUrlsExpireAt' => now()->addMinutes(10)->getTimestampMs()]))
        ->push(liSession('V2', ['uploadUrlsExpireAt' => now()->addMinutes(20)->getTimestampMs()]))]);
    ($this->publish)();

    $this->travel(11)->minutes();
    $target = ($this->poll)();
    expect($target->external_reference)->toBe('urn:li:video:V2')->and(($this->count)('V2-p0'))->toBe(1)->and(($this->count)('V1-p1'))->toBe(0);

    $this->travel(11)->minutes();
    $target = ($this->poll)();
    expect($target->status)->toBe(PostStatus::Failed)->and($target->error_code)->toBe('subida_caducada')->and($target->progress)->not->toHaveKey('linkedin_upload');
});

test('un corte al crear la publicación en un sondeo no la crea otra vez a ciegas', function () {
    liVideoFake(['api.linkedin.com/rest/posts' => Http::sequence()->push(['message' => 'boom'], 503)->push('', 201, ['x-restli-id' => 'urn:li:share:902'])]);
    ($this->upload)();

    $target = ($this->poll)();
    expect($target->status)->toBe(PostStatus::Processing);
    $this->travelTo($target->next_attempt_at->copy()->addSecond());
    $target = ($this->poll)();
    expect($target->status)->toBe(PostStatus::Failed)->and($target->error_code)->toBe('no_verificable');

    // «Reintentar» tampoco pierde la duda.
    app(PostScheduling::class)->reschedule($target->post, now()->addMinute());
    $this->travel(2)->minutes();
    $target = ($this->publish)();
    expect($target->error_code)->toBe('no_verificable')->and(($this->count)('/rest/posts'))->toBe(1);
});

test('un token caducado al crear la publicación en un sondeo se renueva y publica una vez', function () {
    liVideoFake([
        'api.linkedin.com/rest/posts' => Http::sequence()->push(['message' => 'expired'], 401)->push('', 201, ['x-restli-id' => 'urn:li:share:903']),
        'www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 'LI-2', 'expires_in' => 5184000, 'refresh_token' => 'LI-R2']),
    ]);
    ($this->upload)();

    $target = ($this->poll)();
    expect($target->status)->toBe(PostStatus::Published)->and($target->external_id)->toBe('urn:li:share:903');
});

test('editar durante la subida la descarta entera', function () {
    liVideoFake();
    ($this->publish)();
    $target = $this->target->fresh();
    $target->forceFill(['status' => PostStatus::Failed])->save();

    app(PostScheduling::class)->reschedule($target->post, now()->addMinute());
    $this->travel(2)->minutes();
    expect(json_encode($this->target->fresh()->progress))->not->toContain('dms-uploads')->not->toContain('TOK-V1');
    ($this->publish)();

    expect(($this->count)('initializeUpload'))->toBe(2)->and($this->target->fresh()->external_reference)->toBe('urn:li:video:V2');
});

test('una subida que falla no deja sus direcciones de subida en el destino', function () {
    config(['social.linkedin.upload_budget_seconds' => 80]);
    liVideoFake(['www.linkedin.com/dms-uploads/V1-p1' => Http::response(['message' => 'no'], 422)]);

    $target = ($this->publish)();

    expect($target->status)->toBe(PostStatus::Failed)->and((string) json_encode($target->progress))->not->toContain('dms-uploads');
});

test('si se perdió la respuesta al cerrar la subida, se pregunta por el vídeo antes de darlo por fallido', function (array $status, PostStatus $expected, int $posts) {
    $closes = 0;
    liVideoFake([
        'api.linkedin.com/rest/videos?action=finalizeUpload' => function () use (&$closes) {
            return ++$closes === 1 ? throw new ConnectionException('timeout') : Http::response(['message' => 'already finalized'], 400);
        },
        'api.linkedin.com/rest/videos/urn%3Ali%3Avideo%3AV1' => Http::response(...$status),
    ]);
    ($this->upload)();
    expect($this->target->fresh()->status)->toBe(PostStatus::Processing);

    ($this->poll)();
    if ($expected === PostStatus::Published) {
        ($this->poll)();
    }

    expect($this->target->fresh()->status)->toBe($expected)->and(($this->count)('/rest/posts'))->toBe($posts)->and($closes)->toBe(2);
})->with([
    'procesándose' => [[['status' => 'PROCESSING']], PostStatus::Published, 1],
    'listo' => [[['status' => 'AVAILABLE']], PostStatus::Published, 1],
    'sin cerrar' => [[['status' => 'WAITING_UPLOAD']], PostStatus::Failed, 0],
    'sin permiso para consultarlo' => [[['message' => 'no'], 403], PostStatus::Failed, 0],
]);

test('un rechazo al cerrar la subida por primera vez falla sin consultar el vídeo', function () {
    liVideoFake(['api.linkedin.com/rest/videos?action=finalizeUpload' => Http::response(['message' => 'bad token'], 400)]);
    ($this->upload)();

    expect($this->target->fresh()->status)->toBe(PostStatus::Failed)->and($this->target->fresh()->error_message)->toContain('bad token')
        ->and(($this->count)('rest/videos/urn'))->toBe(0);
});
