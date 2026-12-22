<?php

use App\Connectors\Network;
use App\Enums\PostStatus;
use App\Models\Post;
use App\Models\SmartLink;
use App\Models\SmartLinkBlock;
use App\Services\CalendarFeed;
use Illuminate\Support\Facades\Http;
use Tests\Support\WebOnlyFixture;

// Direcciones sin sesión. El .ics lleva la programación de la persona, también la de YouTube, y nada que venga de la respuesta de YouTube.

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo('2026-12-10 09:00:00');
    $this->f = new WebOnlyFixture;
    $this->url = app(CalendarFeed::class)->issue($this->f->user);
    /** Descripción del evento de esa publicación, o nulo si no está en el calendario. */
    $this->event = function (Post $post): ?string {
        $ics = preg_replace('/\r\n[ \t]/', '', $this->get($this->url)->assertOk()->getContent());

        return preg_match("/BEGIN:VEVENT\r\nUID:post-{$post->id}@.*?END:VEVENT/s", $ics, $event) === 1 ? $event[0] : null;
    };
});

test('el .ics muestra una publicación mixta con el estado de sus demás destinos', function (PostStatus $youtube) {
    $this->f->target($this->f->mixed, Network::YouTube)->forceFill(['status' => $youtube])->save();
    $this->f->mixed->syncStatus();

    expect((string) ($this->event)($this->f->mixed))->toContain('Estado: Publicada')->toContain('Redes: Instagram\, YouTube')
        ->not->toContain('youtube.com')->not->toContain('rechazó');
})->with([PostStatus::Failed, PostStatus::Processing, PostStatus::Published]);

test('el .ics omite una publicación mixta que ha fallado en los demás destinos, como cualquier fallida', function () {
    $this->f->target($this->f->mixed, Network::Instagram)->forceFill(['status' => PostStatus::Failed])->save();
    $this->f->target($this->f->mixed, Network::YouTube)->forceFill(['status' => PostStatus::Published])->save();
    $this->f->mixed->syncStatus();

    expect(($this->event)($this->f->mixed))->toBeNull();
});

test('el .ics mantiene una publicación solo de YouTube, sin estado, responda lo que responda', function (PostStatus $youtube) {
    $this->f->target($this->f->only, Network::YouTube)->forceFill(['status' => $youtube, 'error_message' => 'rechazada', 'external_url' => 'https://www.youtube.com/watch?v=x'])->save();
    $this->f->only->syncStatus();

    expect((string) ($this->event)($this->f->only))->toContain('Redes: YouTube')->toContain('texto del destino')
        ->not->toContain('Estado')->not->toContain('rechazada')->not->toContain('youtube.com');
})->with([PostStatus::Scheduled, PostStatus::Publishing, PostStatus::Failed, PostStatus::Published]);

test('el .ics sigue sin borradores ni publicaciones de la papelera', function () {
    $this->f->target($this->f->only, Network::YouTube)->forceFill(['status' => PostStatus::Draft])->save();
    $this->f->only->syncStatus();

    expect(($this->event)($this->f->only))->toBeNull()->and(($this->event)($this->f->draft))->toBeNull()->and(($this->event)($this->f->onlyTrashed))->toBeNull()
        ->and(($this->event)($this->f->own))->toContain('Estado: Publicada');
});

test('el SmartLink enseña las últimas publicaciones de la persona, también las de YouTube, sin cifras ni errores', function () {
    $link = new SmartLink(['slug' => 'marca', 'title' => 'Marca', 'published' => true]);
    $link->forceFill(['user_id' => $this->f->user->id, 'brand_id' => $this->f->brand->id])->save();
    $block = new SmartLinkBlock;
    $block->forceFill(['smart_link_id' => $link->id, 'type' => SmartLinkBlock::TYPE_POSTS, 'label' => 'Últimas', 'data' => ['count' => 3], 'position' => 0])->save();

    $page = $this->get('/l/marca')->assertOk()->getContent();

    expect($page)->toContain('https://www.youtube.com/watch?v='.WebOnlyFixture::SENTINEL.'2')->not->toContain('rechazó');
    foreach (WebOnlyFixture::FIGURES as $figure) {
        expect($page)->not->toContain($figure);
    }
});
