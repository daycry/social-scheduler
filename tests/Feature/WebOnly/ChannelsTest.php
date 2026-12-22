<?php

use App\Analytics\Metric;
use App\Analytics\Period;
use App\Connectors\Network;
use App\Enums\Audience;
use App\Enums\PostStatus;
use App\Jobs\DeliverWebhook;
use App\Jobs\GenerateReport;
use App\Jobs\SendUserWeeklyDigest;
use App\Mail\WeeklyDigest as WeeklyDigestMail;
use App\Models\AccountSnapshot;
use App\Models\Brand;
use App\Models\InboxComment;
use App\Models\MediaAsset;
use App\Models\PostTarget;
use App\Models\Report;
use App\Models\SocialAccount;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use App\Services\AnalyticsService;
use App\Services\Media\ResourceUsage;
use App\Services\Media\UrlGuard;
use App\Services\Posts\PostTransitions;
use App\Services\PostService;
use App\Services\ReportService;
use App\Services\Webhooks\WebhookSubscriptions;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\McpClient;
use Tests\Support\WebOnlyFixture;

uses(McpClient::class);

// Las cifras exactas que reciben los clientes externos y lo que sale sin que nadie lo pida: webhooks, IA e informes. La web lo conserva todo.

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    $this->travelTo('2026-12-10 09:00:00');
    $this->f = new WebOnlyFixture;
    $this->key = $this->f->key();
    $this->api = fn (string $method, string $path, array $body = []) => $this->json($method, '/api/v1/'.$path, $body, ['Authorization' => 'Bearer '.$this->key]);
});

/** @return list<string> */
function webOnlyFigures(string $text): array
{
    return array_values(array_filter([WebOnlyFixture::SENTINEL, ...WebOnlyFixture::FIGURES], fn (string $n) => stripos(str_replace('.', '', $text), $n) !== false));
}

describe('cifras', function () {
    test('las estadísticas externas y los totales de la web suman lo mismo: solo Instagram', function () {
        $query = ['from' => '2026-12-01', 'to' => '2026-12-07'];
        [, $stats] = $this->callTool($this->key, 'get_stats', ['brand_id' => $this->f->brand->uuid] + $query);
        [, $all] = $this->callTool($this->key, 'get_stats', $query);
        $api = ($this->api)('GET', 'brands/'.$this->f->brand->uuid.'/analytics?'.http_build_query($query))->json();
        $web = app(AnalyticsService::class)->summary($this->f->user, $this->f->brand, Period::make($query['from'], $query['to']));
        $total = fn (array $data, string $key) => collect($data['cards'])->firstWhere('key', $key)['total'];

        foreach ([$stats, $api] as $external) {
            expect($total($external, Metric::VIEWS))->toEqual(70)->and($total($external, Metric::FOLLOWERS))->toEqual(100);
        }
        expect(json_encode($all))->toContain('70')->and(webOnlyFigures(json_encode($all)))->toBe([])
            ->and($web['cards'])->toEqual($api['cards'])->and(array_column($web['networks'], 'value'))->toEqualCanonicalizing(['instagram', 'youtube']);
    });

    test('una publicación mixta sale con su estado de Instagram y dice qué red falta', function () {
        [, $post] = $this->callTool($this->key, 'get_post', ['post_id' => $this->f->mixed->uuid]);
        $row = collect(($this->api)('GET', 'brands/'.$this->f->brand->uuid.'/posts')->json())->flatten(1)->filter(fn ($p) => is_array($p))->firstWhere('id', $this->f->mixed->uuid);

        foreach ([$post, $row] as $external) {
            expect($external['status'])->toBe(PostStatus::Published->value)
                ->and(array_column($external['targets'], 'network'))->toBe(['instagram'])
                ->and($external['web_only_networks'])->toBe(['youtube']);
        }
        expect($this->f->mixed->fresh()->status)->toBe(PostStatus::Failed);
    });

    test('las páginas del listado salen completas y sin las publicaciones que solo van a YouTube', function () {
        $ids = [];
        $cursor = null;
        $sizes = [];
        do {
            $page = ($this->api)('GET', 'brands/'.$this->f->brand->uuid.'/posts?limit=2'.($cursor ? '&cursor='.urlencode($cursor) : ''))->assertOk()->json();
            $rows = $page['posts'] ?? $page['data'];
            $cursor = $page['next_cursor'] ?? null;
            $sizes[] = count($rows);
            $ids = [...$ids, ...array_column($rows, 'id')];
        } while ($cursor !== null);

        expect($sizes)->toBe([2, 2])->and($ids)->toEqualCanonicalizing([$this->f->own->uuid, $this->f->mixed->uuid, $this->f->draft->uuid, $this->f->scheduled->uuid]);
    });

    test('las etiquetas sugeridas y las campañas cuentan solo lo de Instagram', function () {
        [, $tags] = $this->callTool($this->key, 'suggest_hashtags', ['brand_id' => $this->f->brand->uuid]);
        [, $campaigns] = $this->callTool($this->key, 'list_campaigns', ['brand_id' => $this->f->brand->uuid]);

        expect($tags['posts'])->toBe(2)->and($tags['tags'])->toHaveCount(1)->and($tags['tags'][0])->toMatchArray(['tag' => 'otono', 'uses' => 2, 'avg_interactions' => 8.5])
            ->and($campaigns['campaigns'][0]['posts_count'])->toBe(4);
    });

    test('las cifras avisan de las redes que faltan solo si la marca tiene alguna', function () {
        $other = Brand::factory()->for($this->f->user)->create();
        SocialAccount::factory()->for($this->f->user)->create(['brand_id' => $other->id]);
        $week = ['from' => '2026-12-01', 'to' => '2026-12-07'];
        $calls = ['get_stats' => $week, 'suggest_hashtags' => [], 'list_campaigns' => [], 'generate_report' => $week + ['format' => 'csv']];
        foreach ($calls as $tool => $arguments) {
            [, $mixed] = $this->callTool($this->key, $tool, ['brand_id' => $this->f->brand->uuid] + $arguments);
            [, $plain] = $this->callTool($this->key, $tool, ['brand_id' => $other->uuid] + $arguments);
            expect($mixed['web_only_networks'] ?? null)->toBe(['youtube'], $tool)->and($plain)->not->toHaveKey('web_only_networks');
        }
        [, $all] = $this->callTool($this->key, 'get_stats', $week);
        [, $instagram] = $this->callTool($this->key, 'get_stats', ['brand_id' => $this->f->brand->uuid, 'network' => 'instagram'] + $week);
        [, $report] = $this->callTool($this->key, 'get_report', ['report_id' => $mixed['id']]);
        $path = fn (Brand $brand) => 'brands/'.$brand->uuid.'/analytics?'.http_build_query($week);

        expect($all['web_only_networks'])->toBe(['youtube'])->and($report['web_only_networks'])->toBe(['youtube'])->and($instagram)->not->toHaveKey('web_only_networks')
            ->and(($this->api)('GET', $path($this->f->brand))->json('web_only_networks'))->toBe(['youtube'])
            ->and(($this->api)('GET', $path($other))->json())->not->toHaveKey('web_only_networks');
    });

    test('las cuentas avisan de las redes que faltan solo si la marca tiene alguna', function () {
        [, $mixed] = $this->callTool($this->key, 'list_accounts', ['brand_id' => $this->f->brand->uuid]);
        $other = Brand::factory()->for($this->f->user)->create();
        SocialAccount::factory()->for($this->f->user)->create(['brand_id' => $other->id]);
        [, $plain] = $this->callTool($this->key, 'list_accounts', ['brand_id' => $other->uuid]);

        expect(array_column($mixed['accounts'], 'network'))->toBe(['instagram'])->and($mixed['web_only_networks'])->toBe(['youtube'])
            ->and($plain)->not->toHaveKey('web_only_networks');
    });

    test('un lote rechaza una a una las publicaciones con YouTube y aplica el resto', function () {
        $only = $this->f->own->replicate(['uuid'])->fill(['text' => 'Programada'])->forceFill(['status' => PostStatus::Scheduled]);
        $only->save();
        PostTarget::factory()->create(['post_id' => $only->id, 'social_account_id' => $this->f->ig->id, 'status' => PostStatus::Scheduled]);
        $arguments = ['action' => 'cancel', 'post_ids' => [$this->f->only->uuid, $this->f->scheduled->uuid, $only->uuid]];
        [, $mcp] = $this->callTool($this->key, 'batch_posts', $arguments);

        expect([$mcp['ok'], $mcp['failed']])->toBe([1, 2]);
        $rejected = collect($mcp['results'])->where('ok', false);
        expect($rejected->pluck('post_id')->all())->toEqualCanonicalizing([$this->f->only->uuid, $this->f->scheduled->uuid])
            ->and(substr_count(json_encode($rejected->all(), JSON_UNESCAPED_UNICODE), WebOnlyFixture::MESSAGE))->toBe(2)
            ->and($only->fresh()->status)->toBe(PostStatus::Draft)
            ->and($this->f->only->fresh()->status)->toBe(PostStatus::Scheduled)->and($this->f->scheduled->fresh()->status)->toBe(PostStatus::Scheduled);
    });

    test('los usos de un archivo salen con el estado de Instagram y sin los del destino de YouTube', function () {
        $uses = fn (MediaAsset $asset) => $this->callTool($this->key, 'manage_resources', ['action' => 'uses', 'brand_id' => $this->f->brand->uuid, 'media_id' => $asset->uuid, 'scope' => 'unclassified'])[1];
        $web = fn (MediaAsset $asset) => app(ResourceUsage::class)->detail($this->f->user, $this->f->brand, $asset->uuid, 'unclassified');
        $mixed = collect($uses($this->f->video)['uses'])->where('id', $this->f->mixed->uuid);
        expect($mixed->pluck('type', 'status')->all())->toBe(['publicada' => 'published'])
            ->and(collect($web($this->f->video)['uses'])->where('id', $this->f->mixed->uuid)->pluck('type', 'status')->all())->toBe(['fallida' => 'post']);

        // Un archivo que solo usa el destino de YouTube: no es un uso fuera de la web, pero se avisa porque impide borrarlo.
        $own = MediaAsset::factory()->video(duration: 45)->for($this->f->user)->create();
        DB::table('post_target_media')->insert(['post_target_id' => $this->f->target($this->f->scheduled, Network::YouTube)->id, 'media_asset_id' => $own->id, 'position' => 0]);
        expect($uses($own))->toMatchArray(['uses' => [], 'total' => 0, 'web_only_networks' => ['youtube']])
            ->and($web($own))->toMatchArray(['total' => 1])->not->toHaveKey('web_only_networks');
    });

    test('la clave de un lote de la web no devuelve su respuesta a un cliente externo, ni al revés', function () {
        $body = ['action' => 'cancel', 'post_ids' => [$this->f->scheduled->uuid], 'idempotency_key' => 'lote-1'];
        $this->actingAs($this->f->user)->postJson('/workflow/posts/batch', $body)->assertOk()->assertJsonPath('ok', 1);
        expect(DB::table('idempotency_keys')->pluck('scope')->all())->toBe(['post-batch']);
        app('auth')->forgetGuards();

        ($this->api)('POST', 'posts/batch', $body)->assertOk()->assertJsonPath('replayed', false)->assertJsonPath('ok', 0)->assertJsonPath('results.0.error', WebOnlyFixture::MESSAGE);
        app('auth')->forgetGuards();
        $this->actingAs($this->f->user)->postJson('/workflow/posts/batch', $body)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('ok', 1);
    });

    test('si YouTube se añade desde la web entre la comprobación y el guardado, el cambio externo se rechaza entero', function (Closure $write) {
        $post = $this->f->own;
        $post->forceFill(['status' => PostStatus::Draft, 'scheduled_at' => '2026-12-20 10:00:00'])->saveQuietly();
        $this->f->target($post, Network::Instagram)->forceFill(['status' => PostStatus::Draft, 'published_at' => null, 'external_id' => null, 'external_url' => null])->saveQuietly();
        $pending = true;
        // Entra justo al abrir la transacción del cambio, que es cuando la comprobación previa ya ha pasado.
        Event::listen(TransactionBeginning::class, function () use (&$pending, $post): void {
            if ($pending && collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))->contains(fn (array $frame) => ($frame['class'] ?? null) === PostService::class)) {
                $pending = false;
                DB::table('post_targets')->insert(['uuid' => (string) Str::uuid7(), 'user_id' => $post->user_id, 'post_id' => $post->id, 'social_account_id' => $this->f->yt->id,
                    'network' => 'youtube', 'content_type' => 'youtube_video', 'status' => 'borrador', 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $write($this->api, $this->f)->assertForbidden()->assertJsonPath('message', WebOnlyFixture::MESSAGE);

        expect($pending)->toBeFalse()->and($post->fresh()->text)->toBe('Solo Instagram #otono')->and($post->fresh()->status)->toBe(PostStatus::Draft);
        Queue::assertNothingPushed();
    })->with([
        'editar' => [fn (Closure $api, WebOnlyFixture $f) => $api('PATCH', 'posts/'.$f->own->uuid, ['text' => 'Cambiado', 'schedule' => false])],
        'publicar ahora' => [fn (Closure $api, WebOnlyFixture $f) => $api('POST', 'posts/'.$f->own->uuid.'/publish')],
    ]);

    test('el triaje en lote no toca los comentarios de YouTube y dice por qué', function () {
        [, $result] = $this->callTool($this->key, 'triage_comments', ['action' => 'read', 'comment_ids' => [$this->f->igComment->uuid, $this->f->ytComment->uuid]]);

        expect($result)->toMatchArray(['done' => 1, 'skipped' => 1, 'rejected' => [['comment_id' => $this->f->ytComment->uuid, 'error' => WebOnlyFixture::MESSAGE]]])
            ->and($this->f->igComment->fresh()->read_at)->not->toBeNull()->and($this->f->ytComment->fresh()->read_at)->toBeNull();
    });
});

describe('web', function () {
    beforeEach(fn () => $this->actingAs($this->f->user));

    test('las páginas con sesión siguen mostrando YouTube', function (Closure $url) {
        expect($this->withoutVite()->get($url($this->f))->assertOk()->getContent())->toContain(WebOnlyFixture::SENTINEL);
    })->with([
        'calendario' => [fn (WebOnlyFixture $f) => '/calendar?view=list&date=2026-12-10'],
        'comentarios' => [fn (WebOnlyFixture $f) => '/inbox'],
        'competidores' => [fn (WebOnlyFixture $f) => '/competitors?network=youtube&brand='.$f->brand->uuid],
        'papelera' => [fn (WebOnlyFixture $f) => '/trash'],
        'publicación' => [fn (WebOnlyFixture $f) => '/posts/'.$f->only->uuid.'/edit'],
        'series' => [fn (WebOnlyFixture $f) => '/workflow/series'],
    ]);

    test('las acciones con sesión siguen funcionando sobre YouTube', function () {
        $this->patchJson('/posts/'.$this->f->only->uuid.'/notes', ['notes' => 'Desde la web']);
        $this->postJson('/workflow/posts/batch', ['action' => 'cancel', 'post_ids' => [$this->f->scheduled->uuid]])->assertOk()->assertJsonPath('ok', 1);
        $this->post('/inbox/'.$this->f->ytComment->uuid.'/read');

        expect($this->f->only->fresh()->notes)->toBe('Desde la web')
            ->and($this->f->scheduled->fresh()->status)->toBe(PostStatus::Draft)
            ->and($this->f->ytComment->fresh()->read_at)->not->toBeNull();
    });
});

describe('webhooks', function () {
    beforeEach(function () {
        app()->instance(UrlGuard::class, new UrlGuard(fn () => ['93.184.216.34']));
        $this->hook = app(WebhookSubscriptions::class)->create($this->f->user, $this->f->brand, ['name' => 'Receptor', 'url' => 'https://hooks.example.test/receiver',
            'events' => array_keys(Webhook::EVENTS), 'secret' => str_repeat('a', 64)]);
        $this->publish = function (Network $network): void {
            $target = $this->f->target($this->f->scheduled, $network);
            $target->forceFill(['status' => PostStatus::Publishing])->saveQuietly();
            app(PostTransitions::class)->transition($target, PostStatus::Published, ['external_id' => 'publicado-'.$network->value]);
        };
        $this->comment = fn (SocialAccount $account) => InboxComment::factory()->create(['user_id' => $this->f->user->id, 'brand_id' => $this->f->brand->id,
            'social_account_id' => $account->id, 'network' => $account->network, 'is_own' => false,
            'post_target_id' => $this->f->target($this->f->scheduled, $account->network)->id]);
    });

    test('lo que pasa en YouTube no genera eventos y lo de Instagram sí', function () {
        ($this->publish)(Network::YouTube);
        ($this->comment)($this->f->yt);
        expect(WebhookEvent::query()->withoutGlobalScopes()->count())->toBe(0);
        Queue::assertNotPushed(DeliverWebhook::class);

        ($this->publish)(Network::Instagram);
        ($this->comment)($this->f->ig);
        expect(WebhookEvent::query()->withoutGlobalScopes()->count())->toBe(2);
        Queue::assertPushed(DeliverWebhook::class, 2);
    });

    test('una entrega de YouTube guardada antes del cambio se cancela sin enviarla', function () {
        ($this->publish)(Network::Instagram);
        $delivery = WebhookDelivery::ownedBy($this->f->user->id)->sole();
        $event = WebhookEvent::query()->withoutGlobalScopes()->sole();
        DB::table('webhook_events')->where('id', $event->id)->update(['body' => str_replace('"instagram"', '"youtube"', $event->body)]);

        app()->call([Queue::pushed(DeliverWebhook::class)->sole(), 'handle']);

        expect($delivery->fresh())->status->toBe('cancelled')->last_error->toBe('web_only_network');
        Http::assertNothingSent();
    });
});

describe('resumen semanal', function () {
    beforeEach(function () {
        Mail::fake();
        config(['social.ai.enabled' => true, 'social.ai.api_key' => 'sk-test', 'social.ai.daily_limit' => 20]);
        Http::fake(['api.anthropic.com/*' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode(['text' => 'Semana estable.'])]]])]);
        $this->f->user->forceFill(['weekly_digest_ai' => true, 'notify_weekly_digest' => true, 'notify_by_mail' => true])->save();
        $this->travelTo('2026-12-14 09:00:00');
        $this->week = fn (SocialAccount $account, int $views, int $followers) => collect(range(7, 13))->each(fn (int $day) => AccountSnapshot::withoutUserScope()->updateOrCreate(
            ['social_account_id' => $account->id, 'date' => sprintf('2026-12-%02d', $day)],
            ['user_id' => $account->user_id, 'brand_id' => $account->brand_id, 'network' => $account->network, 'collected_at' => now(), 'settled_at' => now(),
                'metrics' => array_merge(Metric::blankAccount(), [Metric::VIEWS => $views, Metric::FOLLOWERS => $followers])]));
        $this->digest = fn () => app()->call([new SendUserWeeklyDigest($this->f->user->id, '2026-12-14'), 'handle']);
    });

    test('al proveedor de IA solo viajan las cifras de Instagram y el correo lleva las de YouTube aparte', function () {
        ($this->week)($this->f->ig, 10, 100);
        ($this->week)($this->f->yt, 7311731, 8422842);
        $this->f->target($this->f->published, Network::YouTube)->forceFill(['published_at' => '2026-12-08 10:00:00'])->save();
        $onlyYouTube = Brand::factory()->for($this->f->user)->create(['name' => 'Marca de canal']);
        ($this->week)(SocialAccount::factory()->for($this->f->user)->create(['brand_id' => $onlyYouTube->id, 'network' => Network::YouTube]), 7311731, 8422842);

        ($this->digest)();

        Http::assertSentCount(1);
        $body = json_encode(Http::recorded()->sole()[0]->data(), JSON_UNESCAPED_UNICODE);
        expect($body)->toContain('Marca mixta')->toContain('70')->not->toContain('Marca de canal')->not->toContain('YouTube')->and(webOnlyFigures($body))->toBe([])
            ->and(stripslashes($body))->toContain('"publicadas":0');
        Mail::assertSent(WeeklyDigestMail::class, function (WeeklyDigestMail $mail) {
            $brand = collect($mail->digest['brands'])->firstWhere('name', 'Marca mixta');
            $views = fn (array $metrics) => collect($metrics)->firstWhere('label', 'Visualizaciones')['value'];
            $mail->assertSeeInHtml('sin contar las de YouTube')->assertSeeInText('sin contar las de YouTube');

            return $mail->digest['ai'] === 'Semana estable.' && $views($brand['metrics']) === '70' && $views($brand['channels'][0]['metrics']) === '51.182.117';
        });
    });

    test('si solo hay marcas de YouTube no se llama a la IA y el correo sale sin párrafo', function () {
        ($this->week)($this->f->yt, 7311731, 8422842);
        $this->f->ig->forceFill(['status' => SocialAccount::STATUS_DISCONNECTED])->save();

        ($this->digest)();

        Http::assertNothingSent();
        Mail::assertSent(WeeklyDigestMail::class, fn (WeeklyDigestMail $mail) => $mail->digest['ai'] === null && $mail->digest['ai_excludes'] === []);
    });
});

describe('informes', function () {
    beforeEach(function () {
        Storage::fake('local');
        $this->contents = function (Report $report): string {
            (new GenerateReport($report->id))->handle(app(ReportService::class));
            $report->refresh();
            expect($report->status)->toBe(Report::STATUS_READY, (string) $report->error);

            return Storage::disk('local')->get($report->path);
        };
    });

    test('el informe pedido por MCP o API se genera sin YouTube y el de la web lo incluye', function () {
        $input = ['format' => 'csv', 'from' => '2026-12-01', 'to' => '2026-12-07'];
        [, $mcp] = $this->callTool($this->key, 'generate_report', ['brand_id' => $this->f->brand->uuid] + $input);
        $api = ($this->api)('POST', 'brands/'.$this->f->brand->uuid.'/reports', $input)->json();
        foreach ([$mcp, $api] as $requested) {
            $report = Report::withoutUserScope()->where('uuid', $requested['id'])->sole();
            $csv = ($this->contents)($report);
            expect($report->audience)->toBe(Audience::External)->and(webOnlyFigures($csv))->toBe([])
                ->and($csv)->not->toContain('YouTube')->and($csv)->toContain('Instagram')
                ->and($report->source_account_ids)->toBe([$this->f->ig->id]);
            [$error, $status] = $this->callTool($this->key, 'get_report', ['report_id' => $report->uuid]);
            expect($error)->toBeFalse()->and($status['status'])->toBe(Report::STATUS_READY);
            ($this->api)('GET', 'reports/'.$report->uuid)->assertOk();
        }

        $this->actingAs($this->f->user)->post('/reports', ['brand_id' => $this->f->brand->uuid, 'formats' => ['csv'], 'from' => '2026-12-01', 'to' => '2026-12-07', 'compare' => 'none'])->assertSessionHasNoErrors();
        $web = Report::withoutUserScope()->latest('id')->first();
        expect($web->audience)->toBe(Audience::Web)->and(webOnlyFigures(($this->contents)($web)))->not->toBe([]);
    });

    test('la lista de la web distingue los informes que no incluyen todas las redes de la marca', function () {
        $other = Brand::factory()->for($this->f->user)->create();
        $external = Report::factory()->create(['user_id' => $this->f->user->id, 'brand_id' => $this->f->brand->id, 'audience' => Audience::External]);
        $plain = Report::factory()->create(['user_id' => $this->f->user->id, 'brand_id' => $other->id, 'audience' => Audience::External]);

        $rows = collect($this->withoutVite()->actingAs($this->f->user)->get('/reports')->assertOk()->viewData('page')['props']['reports'])->pluck('excludes', 'id');

        expect($rows[$external->uuid])->toBe('YouTube')->and($rows[$plain->uuid])->toBeNull()->and($rows[$this->f->report->uuid])->toBeNull();
    });

    test('un informe web se entrega fuera solo si consta que no incluye YouTube', function (array $attributes, int $status) {
        $sources = array_map(fn (string $account) => $account === 'desaparecida' ? 999999 : $this->f->{$account}->id, $attributes['sources'] ?? []);
        $this->f->report->forceFill(['source_account_ids' => isset($attributes['sources']) ? $sources : null] + array_diff_key($attributes, ['sources' => 0]))->save();
        Storage::disk('local')->put($this->f->report->path, 'a,b');

        ($this->api)('GET', 'reports/'.$this->f->report->uuid)->assertStatus($status);
    })->with([
        'solo Instagram' => [['sources' => ['ig']], 200],
        'con YouTube' => [['sources' => ['ig', 'yt']], 403],
        'sin fuentes registradas' => [[], 403],
        'cuenta que ya no existe' => [['sources' => ['ig', 'desaparecida']], 403],
        'en curso' => [['status' => Report::STATUS_PENDING], 403],
    ]);

    test('un informe web antiguo de una marca que nunca tuvo YouTube sigue disponible', function () {
        $brand = Brand::factory()->for($this->f->user)->create();
        SocialAccount::factory()->for($this->f->user)->create(['brand_id' => $brand->id]);
        $report = Report::factory()->create(['user_id' => $this->f->user->id, 'brand_id' => $brand->id, 'from' => '2026-12-01', 'to' => '2026-12-07']);

        ($this->api)('GET', 'reports/'.$report->uuid)->assertOk();
    });

    test('la migración se puede deshacer y rehacer: los informes guardados quedan como de la web', function () {
        $migration = require database_path('migrations/2026_12_22_180000_add_audience_to_reports.php');
        $migration->down();
        expect(Schema::hasColumn('reports', 'audience'))->toBeFalse();
        $migration->up();
        expect($this->f->report->fresh()->audience)->toBe(Audience::Web);
    });
});
