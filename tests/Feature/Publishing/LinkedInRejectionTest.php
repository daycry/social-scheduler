<?php

use App\Enums\ContentType;
use App\Enums\PostStatus;
use App\Jobs\PublishPostTarget;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Support\NewNetworksFake;

// Revisión, punto 1: LinkedIn sin `r_member_social` no deja comprobar lo enviado, así que un rechazo tiene que borrar la marca de envío.

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    $this->account = NewNetworksFake::linkedinAccount(['scopes' => ['w_member_social'], 'refresh_token' => 'LI-R1']);
    $post = Post::factory()->create(['brand_id' => $this->account->brand_id, 'user_id' => $this->account->user_id, 'text' => 'Hola', 'scheduled_at' => now()->subMinute(), 'status' => PostStatus::Scheduled]);
    $this->target = PostTarget::factory()->create([
        'post_id' => $post->id, 'user_id' => $this->account->user_id, 'social_account_id' => $this->account->id, 'network' => 'linkedin', 'content_type' => ContentType::LinkedInText,
    ]);
    $this->publish = function (): PostTarget {
        app()->call([new PublishPostTarget($this->target->id), 'handle']);

        return $this->target->fresh();
    };
    $this->created = Http::response('', 201, ['x-restli-id' => 'urn:li:share:901']);
});

test('un 401 al crear la publicación renueva el token y publica una sola vez', function () {
    Http::fake([
        'api.linkedin.com/rest/posts' => Http::sequence()->push(['message' => 'expired'], 401)->pushResponse($this->created),
        'www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 'LI-2', 'expires_in' => 5184000, 'refresh_token' => 'LI-R2']),
    ]);

    $target = ($this->publish)();

    expect($target->status)->toBe(PostStatus::Published)->and($target->external_id)->toBe('urn:li:share:901')
        ->and($this->account->fresh()->status)->toBe(SocialAccount::STATUS_ACTIVE);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/rest/posts') && $r->header('Authorization') === ['Bearer LI-2']);
});

test('si la renovación no responde, el siguiente intento publica en vez de darlo por enviado', function () {
    Http::fake([
        'api.linkedin.com/rest/posts' => Http::sequence()->push(['message' => 'expired'], 401)->pushResponse($this->created),
        'www.linkedin.com/oauth/v2/accessToken' => Http::sequence()->push(['error' => 'server_error'], 503)->push(['access_token' => 'LI-2', 'expires_in' => 5184000]),
    ]);

    $target = ($this->publish)();
    expect($target->status)->toBe(PostStatus::Scheduled)->and($target->delivery_uncertain)->toBeFalse();

    $this->travelTo($target->next_attempt_at->copy()->addSecond());
    expect(($this->publish)()->status)->toBe(PostStatus::Published);
});

test('un límite de ritmo tampoco deja la publicación como enviada', function () {
    Http::fake(['api.linkedin.com/rest/posts' => Http::sequence()->push(['message' => 'slow down'], 429)->pushResponse($this->created)]);

    $target = ($this->publish)();
    expect($target->status)->toBe(PostStatus::Scheduled);

    $this->travelTo($target->next_attempt_at->copy()->addSecond());
    expect(($this->publish)()->status)->toBe(PostStatus::Published);
});

test('un corte de red sí conserva la duda y no publica otra vez a ciegas', function () {
    Http::fake(['api.linkedin.com/rest/posts' => Http::sequence()->push(['message' => 'boom'], 503)->pushResponse($this->created)]);

    $this->travelTo(($this->publish)()->next_attempt_at->copy()->addSecond());
    $target = ($this->publish)();

    expect($target->status)->toBe(PostStatus::Failed)->and($target->error_code)->toBe('no_verificable');
    Http::assertSentCount(1);
});
