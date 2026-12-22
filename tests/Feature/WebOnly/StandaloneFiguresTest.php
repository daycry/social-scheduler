<?php

use App\Analytics\DashboardSnapshotCache;
use App\Analytics\Metric;
use App\Analytics\Period;
use App\Connectors\Network;
use App\Enums\Audience;
use App\Enums\PostStatus;
use App\Jobs\GenerateReport;
use App\Models\AccountSnapshot;
use App\Models\Brand;
use App\Models\Goal;
use App\Models\Post;
use App\Models\PostMetricSnapshot;
use App\Models\PostTarget;
use App\Models\Report;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\AggregateAnalytics;
use App\Services\AnalyticsService;
use App\Services\Autolists\RecycleService;
use App\Services\CampaignAnalytics;
use App\Services\CompetitorService;
use App\Services\Goals\GoalObservations;
use App\Services\GoalService;
use App\Services\HashtagStats;
use App\Services\ReportService;
use App\Services\WeeklyDigest;
use App\Services\YouTubeDataService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\WebOnlyFixture;

// Las cifras de YouTube no se combinan con las de otras redes ni con las de otro canal: van aparte, con el aviso de lo que calcula la
// aplicación y sin puestos. Instagram suma 10 visualizaciones al día y 100 seguidores; el canal de la marca, las cifras de WebOnlyFixture.

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    config(['social.analytics.all_brands_cache_minutes' => 0]);
    $this->travelTo('2026-12-10 09:00:00');
    $this->f = new WebOnlyFixture;
    $this->period = Period::make('2026-12-01', '2026-12-07');
    $this->notice = Network::YouTube->metricsNotice();
    $this->second = fn (?Brand $brand = null): SocialAccount => tap(
        SocialAccount::factory()->for($this->f->user)->create(['brand_id' => ($brand ?? $this->f->brand)->id, 'network' => Network::YouTube, 'name' => 'Zeta']),
        fn (SocialAccount $account) => standaloneDay($account, '2026-12-07', 3, 40),
    );
    $this->onlyYouTube = fn () => $this->f->ig->forceFill(['status' => SocialAccount::STATUS_DISCONNECTED])->save();
    $this->web = $this->actingAs($this->f->user);
});

function standaloneDay(SocialAccount $account, string $date, int $views, int $followers, ?int $interactions = null): void
{
    AccountSnapshot::withoutUserScope()->create(['user_id' => $account->user_id, 'brand_id' => $account->brand_id, 'social_account_id' => $account->id,
        'network' => $account->network, 'date' => $date, 'collected_at' => now(), 'settled_at' => now(),
        'metrics' => array_merge(Metric::blankAccount(), [Metric::VIEWS => $views, Metric::FOLLOWERS => $followers, Metric::INTERACTIONS => $interactions])]);
}

/** @param  list<array<string, mixed>>  $cards */
function standaloneTotal(array $cards, string $key): int|float|null
{
    return collect($cards)->firstWhere('key', $key)['total'];
}

test('solo YouTube va aparte y solo YouTube lleva aviso', function () {
    $alone = array_filter(Network::cases(), fn (Network $n) => $n->standsAlone());

    expect(array_values($alone))->toBe([Network::YouTube])->and(Network::standaloneValues())->toBe(['youtube'])
        ->and($this->notice)->toContain('calculadas por Social Scheduler')->toContain('No son cifras de YouTube')
        ->and(Network::Instagram->metricsNotice())->toBeNull()
        ->and(Network::totalLabel([]))->toBe('Todas')->and(Network::totalLabel(['youtube', 'youtube']))->toBe('Todas salvo YouTube');
});

describe('resumen', function () {
    test('los totales de la marca no cuentan YouTube y cada canal sale con sus cifras', function () {
        ($this->second)();
        $svc = app(AnalyticsService::class);
        $summary = $svc->summary($this->f->user, $this->f->brand, $this->period);
        $channels = $svc->channels($this->f->user, $this->f->brand, $this->period);

        expect(standaloneTotal($summary['cards'], Metric::VIEWS))->toEqual(70)->and(standaloneTotal($summary['cards'], Metric::FOLLOWERS))->toEqual(100)
            ->and(collect($summary['cards'])->pluck('by_network')->collapse()->pluck('network')->unique()->all())->toBe(['instagram'])
            ->and(array_column($summary['networks'], 'value'))->toEqualCanonicalizing(['instagram', 'youtube'])
            ->and(array_column($channels, 'label'))->toBe(['YouTube · '.$this->f->yt->name, 'YouTube · Zeta'])
            ->and(standaloneTotal($channels[0]['cards'], Metric::VIEWS))->toEqual(51182117)->and(standaloneTotal($channels[1]['cards'], Metric::VIEWS))->toEqual(3)
            ->and(array_column($channels[0]['cards'], 'key'))->not->toContain(Metric::REACH)
            ->and(array_unique(array_column($channels, 'notice')))->toBe([$this->notice])
            ->and($svc->channels($this->f->user, $this->f->brand, $this->period, audience: Audience::External))->toBe([]);
    });

    test('el resumen guardado en caché devuelve lo mismo que el calculado', function () {
        ($this->second)();
        $svc = app(AnalyticsService::class);
        $read = fn (bool $cache) => [$svc->summary($this->f->user, $this->f->brand, $this->period, null, $cache), $svc->channels($this->f->user, $this->f->brand, $this->period, null, $cache)];

        $plain = $read(false);
        expect($read(true))->toEqual($plain)->and($read(true))->toEqual($plain);
    });

    test('las tarjetas de un canal no comparten caché con el resumen que lo sumaba', function () {
        ($this->onlyYouTube)();
        $accounts = SocialAccount::withoutUserScope()->whereKey($this->f->yt->id)->get();
        DashboardSnapshotCache::remember($this->f->user, $this->f->brand, $this->period, null, null, $accounts, fn () => ['cards' => []]);

        expect(standaloneTotal(app(AnalyticsService::class)->channels($this->f->user, $this->f->brand, $this->period, null, true)[0]['cards'], Metric::VIEWS))->toEqual(51182117);
    });

    test('al retirar los datos de un canal, desaparece en el acto de «Todas las marcas»', function () {
        config(['social.analytics.all_brands_cache_minutes' => 5]);
        $read = fn () => json_encode(app(AggregateAnalytics::class)->channels($this->f->user, $this->period));
        expect($read())->toContain('51182117')->toContain(WebOnlyFixture::SENTINEL);

        DB::transaction(fn () => app(YouTubeDataService::class)->purge($this->f->yt, 'test'));
        expect($read())->not->toContain('51182117')->not->toContain(WebOnlyFixture::SENTINEL);
    });

    test('un canal ajeno no aparece', function () {
        $other = User::factory()->create();
        expect(fn () => app(AnalyticsService::class)->channels($other, $this->f->brand, $this->period))->toThrow(Exception::class);
    });

    test('la página de resumen y la de todas las marcas reciben los canales y el aviso', function () {
        $query = ['from' => '2026-12-01', 'to' => '2026-12-07'];
        $this->web->get(route('dashboard', ['brand_id' => $this->f->brand->uuid] + $query))->assertInertia(fn (Assert $page) => $page
            ->has('channels', 1)->where('channels.0.id', $this->f->yt->uuid)
            ->where('shell.networks', fn ($networks) => collect($networks)->where('stands_alone', true)->pluck('metrics_notice', 'value')->all() === ['youtube' => $this->notice]));
        $this->web->get(route('dashboard.all', $query))->assertInertia(fn (Assert $page) => $page
            ->has('channels', 1)->where('channels.0.brand.name', 'Marca mixta')
            ->where('summary.brands.0.values.views', 70));
    });

    test('todas las marcas: dos canales de marcas distintas no se suman', function () {
        ($this->second)(Brand::factory()->for($this->f->user)->create(['name' => 'Zeta marca']));
        $all = app(AggregateAnalytics::class);
        $channels = $all->channels($this->f->user, $this->period);

        expect(standaloneTotal($all->summary($this->f->user, $this->period)['cards'], Metric::VIEWS))->toEqual(70)
            ->and(array_map(fn (array $c) => [$c['brand']['name'], standaloneTotal($c['cards'], Metric::VIEWS)], $channels))->toEqual([['Marca mixta', 51182117], ['Zeta marca', 3]]);
    });

    test('la página de YouTube es de un canal y se puede elegir otro; la de Instagram sigue sumando sus cuentas', function () {
        $zeta = ($this->second)();
        $url = fn (array $extra = []) => route('dashboard.network', ['network' => 'youtube', 'brand_id' => $this->f->brand->uuid, 'from' => '2026-12-01', 'to' => '2026-12-07'] + $extra);
        $views = fn (int $total) => fn ($metrics) => collect($metrics)->firstWhere('key', 'views')['total'] === $total;

        $this->web->get($url())->assertInertia(fn (Assert $page) => $page->where('detail.account', $this->f->yt->uuid)->has('detail.accounts', 2)
            ->where('detail.metrics', $views(51182117))->where('detail.posts_total', 1));
        $this->web->get($url(['account' => $zeta->uuid]))->assertInertia(fn (Assert $page) => $page->where('detail.account', $zeta->uuid)
            ->where('detail.metrics', $views(3))->where('detail.posts_total', 0));
        $this->web->get($url(['account' => $this->f->ig->uuid]))->assertInertia(fn (Assert $page) => $page->where('detail.account', $this->f->yt->uuid));

        $more = SocialAccount::factory()->for($this->f->user)->create(['brand_id' => $this->f->brand->id, 'network' => Network::Instagram]);
        standaloneDay($more, '2026-12-07', 5, 1);
        $instagram = app(AnalyticsService::class)->network($this->f->user, $this->f->brand, Network::Instagram, $this->period);
        expect(standaloneTotal($instagram['metrics'], Metric::VIEWS))->toEqual(75)->and($instagram)->not->toHaveKey('account');
    });
});

describe('exportaciones e informes', function () {
    test('el CSV de analítica separa los canales, dice qué falta en el total y lleva el aviso', function (bool $oneBrand) {
        $csv = $this->web->get(route('exports.analytics', ($oneBrand ? ['brand_id' => $this->f->brand->uuid] : []) + ['from' => '2026-12-01', 'to' => '2026-12-07']))->streamedContent();
        $label = 'YouTube · '.$this->f->yt->name;

        expect($csv)->toContain('"Todas salvo YouTube";"Visualizaciones";"flujo";70;;;""')
            ->toContain("\"Marca mixta\";\"{$label}\";\"Visualizaciones\";\"flujo\";51182117;;;\"{$this->notice}\"")
            ->not->toContain('51182187')->not->toContain('"Todas";');
    })->with([true, false]);

    test('el CSV de publicaciones avisa solo en las filas de YouTube', function () {
        $lines = collect(explode("\n", $this->web->get(route('exports.posts', ['view' => 'month', 'date' => '2026-12-15', 'brand_id' => $this->f->brand->uuid]))->streamedContent()))->filter(fn ($l) => str_contains($l, 'propio') || str_contains($l, 'canal'));

        expect($lines)->not->toBeEmpty();
        $lines->each(fn (string $line) => expect(str_contains($line, $this->notice))->toBe(str_contains($line, '"YouTube"')));
    });

    test('el informe lleva una sección por canal, sin sumarlos, en PDF, CSV y vista previa', function () {
        ($this->second)();
        $svc = app(ReportService::class);
        $data = $svc->dataset($this->f->user, $this->f->brand, $this->period);

        expect(standaloneTotal($data['cards'], Metric::VIEWS))->toEqual(70)->and($data['combined'])->toBeTrue()
            ->and(collect($data['networks'])->pluck('label')->all())->toEqualCanonicalizing(['Instagram', 'YouTube · '.$this->f->yt->name, 'YouTube · Zeta'])
            ->and(collect($data['networks'])->firstWhere('label', 'YouTube · Zeta')['posts'])->toBe([])
            ->and(collect($data['networks'])->firstWhere('label', 'YouTube · '.$this->f->yt->name)['posts'])->toHaveCount(1)
            ->and(collect($data['timeline']['points'])->sum('value'))->toEqual(70)
            ->and(collect($data['channels'][0]['timeline']['points'])->sum('value'))->toEqual(51182117);

        $csv = $svc->csv($data);
        expect($csv)->toContain('todas salvo YouTube')->toContain($this->notice)->not->toContain('51182187')->not->toContain('51182190');

        foreach ([[], [['type' => 'kpis', 'title' => null, 'text' => null, 'data' => []], ['type' => 'evolution', 'title' => null, 'text' => null, 'data' => []], ['type' => 'top_posts', 'title' => null, 'text' => null, 'data' => []]]] as $blocks) {
            $html = view('reports.brand', ['data' => ['blocks' => $blocks] + $data, 'branding' => ['color' => '#4f46e5', 'logo' => null, 'footer' => ''],
                'sections' => ['summary', 'networks', 'top_posts', 'notes']])->render();
            expect($html)->toContain('YouTube · Zeta')->toContain('51.182.117')->toContain($this->notice)->toContain('No incluyen YouTube')->not->toContain('51.182.187');
        }
    });

    test('la vista previa lleva el aviso de cada canal, también en las publicaciones destacadas', function () {
        $json = $this->web->postJson(route('reports.preview'), ['brand_id' => $this->f->brand->uuid, 'from' => '2026-12-01', 'to' => '2026-12-07',
            'blocks' => [['type' => 'kpis'], ['type' => 'top_posts']]])->assertOk()->json();

        expect(collect($json['networks'])->pluck('notice', 'label')->all())->toEqualCanonicalizing(['Instagram' => null, 'YouTube · '.$this->f->yt->name => $this->notice])
            ->and($json['channels'][0]['notice'])->toBe($this->notice)->and($json['combined'])->toBeTrue();
    });

    test('sin redes ni canales que enseñar, el informe conserva sus totales sin datos', function (bool $external) {
        ($this->onlyYouTube)();
        if (! $external) {
            $this->f->yt->forceFill(['status' => SocialAccount::STATUS_DISCONNECTED])->save();
        }
        $data = app(ReportService::class)->dataset($this->f->user, $this->f->brand, $this->period, audience: $external ? Audience::External : Audience::Web);
        $html = view('reports.brand', ['data' => $data, 'branding' => ['color' => '#4f46e5', 'logo' => null, 'footer' => ''], 'sections' => ['summary']])->render();

        expect($data['combined'])->toBeTrue()->and($html)->toContain('Alcance')->toContain('No disponible')->not->toContain('YouTube');
    })->with([true, false]);

    test('un informe de una marca que solo tiene YouTube no enseña totales vacíos', function () {
        ($this->onlyYouTube)();
        $data = app(ReportService::class)->dataset($this->f->user, $this->f->brand, $this->period);
        $html = view('reports.brand', ['data' => $data, 'branding' => ['color' => '#4f46e5', 'logo' => null, 'footer' => ''], 'sections' => ['summary']])->render();

        expect($data['combined'])->toBeFalse()->and($html)->toContain('51.182.117')->not->toContain('Alcance');
    });

    test('el PDF se genera de verdad y conserva las cuentas de las que salen los datos', function () {
        Storage::fake('local');
        $report = Report::factory()->create(['user_id' => $this->f->user->id, 'brand_id' => $this->f->brand->id, 'format' => 'pdf', 'from' => '2026-12-01', 'to' => '2026-12-07']);
        (new GenerateReport($report->id))->handle(app(ReportService::class));

        expect($report->refresh()->status)->toBe(Report::STATUS_READY, (string) $report->error)
            ->and($report->source_account_ids)->toEqualCanonicalizing([$this->f->ig->id, $this->f->yt->id]);
    });
});

describe('resumen semanal', function () {
    beforeEach(function () {
        $this->travelTo('2026-12-14 09:00:00');
        foreach ([[$this->f->ig, 10, 100], [$this->f->yt, 7311731, 8422842]] as [$account, $views, $followers]) {
            standaloneDay($account, '2026-12-09', $views, $followers);
        }
        $this->digest = fn () => app(WeeklyDigest::class)->build($this->f->user, 'UTC', CarbonImmutable::now())['brands'][0];
    });

    test('la marca y su canal van por separado y YouTube no compite por la mejor publicación', function () {
        foreach ([PostTarget::withoutUserScope()->where('post_id', $this->f->own->id)->sole(), $this->f->target($this->f->published, Network::YouTube)] as $target) {
            $target->forceFill(['published_at' => '2026-12-09 10:00:00'])->save();
        }
        $brand = ($this->digest)();
        $views = fn (array $metrics) => collect($metrics)->firstWhere('label', 'Visualizaciones')['value'];

        expect($views($brand['metrics']))->toBe('20')->and($views($brand['channels'][0]['metrics']))->toBe('14.623.462')
            ->and($brand['best']['network'])->toBe('Instagram')
            ->and($brand['channels'][0]['best'])->toMatchArray(['network' => 'YouTube · '.$this->f->yt->name, 'views' => '7.311.731']);
        foreach (['mail.weekly-digest', 'mail.weekly-digest-text'] as $view) {
            expect(view($view, ['brands' => [$brand], 'period' => 'x', 'ai' => null, 'aiExcludes' => '', 'dashboardUrl' => 'x', 'unsubscribeUrl' => 'x', 'preferencesUrl' => 'x'])->render())
                ->toContain('Mejor publicación (Instagram)')->toContain('7.311.731 visualizaciones')->toContain($this->notice);
        }
    });

    test('una marca que solo tiene YouTube conserva su resumen, sin filas vacías', function () {
        ($this->onlyYouTube)();
        $brand = ($this->digest)();

        expect($brand['has_data'])->toBeTrue()->and($brand['metrics'])->toBe([])->and($brand['channels'])->toHaveCount(1);
    });
});

describe('campañas, reciclado, etiquetas, objetivos y competidores', function () {
    test('la campaña suma solo las demás redes y lista cada canal', function () {
        $summary = app(CampaignAnalytics::class)->summary($this->f->user, $this->f->campaign);

        expect($summary['kpis']['views'])->toEqual(43)->and($summary['kpis']['interactions'])->toEqual(17)
            ->and(array_column($summary['by_network'], 'network'))->toBe(['instagram'])
            ->and(collect($summary['daily'])->sum('views'))->toEqual(43)
            ->and($summary['channels'])->toHaveCount(1)
            ->and($summary['channels'][0])->toMatchArray(['id' => $this->f->yt->uuid, 'label' => 'YouTube · '.$this->f->yt->name, 'targets' => 1, 'views' => 7311731])
            ->and(collect($summary['channels'][0]['daily'])->sum('views'))->toEqual(7311731);
    });

    test('el reciclado no suma YouTube y una publicación solo de YouTube usa un único destino', function () {
        $zeta = ($this->second)();
        config(['social.recycle.min_interval_days' => 1, 'social.recycle.min_age_days' => 1, 'social.recycle.min_views' => 1]);
        $target = function (Post $post, SocialAccount $account, int $views, int $interactions): void {
            $row = PostTarget::factory()->create(['post_id' => $post->id, 'social_account_id' => $account->id, 'network' => $account->network,
                'status' => PostStatus::Published, 'published_at' => '2026-10-01 10:00:00', 'external_id' => 'x'.uniqid()]);
            PostMetricSnapshot::create(['user_id' => $post->user_id, 'post_target_id' => $row->id, 'social_account_id' => $account->id, 'network' => $account->network,
                'date' => '2026-12-07', 'metrics' => [Metric::VIEWS => $views, Metric::INTERACTIONS => $interactions]]);
        };
        $post = fn (string $text) => Post::factory()->for($this->f->user)->create(['brand_id' => $this->f->brand->id, 'text' => $text, 'status' => PostStatus::Published, 'scheduled_at' => null]);
        $mixed = $post('Mixta');
        $target($mixed, $this->f->ig, 1000, 50);
        $target($mixed, $this->f->yt, 9000, 900);
        $alone = $post('Dos canales');
        $target($alone, $this->f->yt, 2000, 100);
        $target($alone, $zeta, 3000, 600);
        $proposals = collect(app(RecycleService::class)->proposals($this->f->user, $this->f->brand)['proposals'])->keyBy('text');

        expect($proposals['Mixta'])->toMatchArray(['views' => 1000, 'interactions' => 50, 'engagement_rate' => 5.0])
            ->and(collect($proposals['Mixta']['targets'])->pluck('counted', 'network')->all())->toEqualCanonicalizing(['instagram' => true, 'youtube' => false])
            ->and($proposals['Dos canales'])->toMatchArray(['views' => 3000, 'interactions' => 600, 'engagement_rate' => 20.0])
            ->and(collect($proposals['Dos canales']['targets'])->where('counted', true)->pluck('account_id')->all())->toBe([$zeta->id]);
    });

    test('las etiquetas sin red elegida no promedian YouTube; al pedir YouTube, solo YouTube', function () {
        $svc = app(HashtagStats::class);
        $all = $svc->suggest($this->f->user, $this->f->brand);

        expect($all['posts'])->toBe(2)->and($all['tags'][0])->toMatchArray(['tag' => 'otono', 'avg_interactions' => 8.5])
            ->and($svc->suggest($this->f->user, $this->f->brand, Network::YouTube)['posts'])->toBeGreaterThan(0);
    });

    test('un objetivo de toda la marca no cuenta YouTube y el de un canal sí mide ese canal', function () {
        standaloneDay($this->f->ig, '2026-12-09', 1, 100);
        standaloneDay($this->f->yt, '2026-12-09', 1, 8422842);
        $read = fn (?int $account) => app(GoalObservations::class)->read($this->f->user, $this->f->brand,
            (new Goal)->forceFill(['kind' => 'milestone', 'metric' => 'followers', 'social_account_id' => $account]))['current'];

        expect($read(null))->toEqual(100)->and($read($this->f->yt->id))->toEqual(8422842);
        $this->web->get(route('goals.index', ['brand_id' => $this->f->brand->uuid]))
            ->assertInertia(fn (Assert $page) => $page->where('accounts', fn ($accounts) => collect($accounts)->contains('network', 'youtube')));
    });

    test('el aviso de un objetivo lleva la nota solo si es de un canal', function (string $account, bool $noted) {
        foreach (['2026-12-08' => 1000, '2026-12-09' => 500] as $date => $followers) {
            standaloneDay($this->f->{$account}, $date, 1, $followers);
        }
        $goals = app(GoalService::class);
        $goal = $goals->create($this->f->user, $this->f->brand, ['name' => 'Caída', 'kind' => 'drop', 'metric' => 'followers', 'threshold' => 5, 'social_account_id' => $this->f->{$account}->id]);
        $message = $goals->evaluate($this->f->user, $goal)->payload['message'];

        expect($message)->toContain('Caída del 50%')->and(str_contains($message, $this->notice))->toBe($noted);
    })->with([['yt', true], ['ig', false]]);

    test('la migración retira la última lectura de los objetivos de toda la marca y respeta las demás', function () {
        $make = fn (string $kind, ?int $account) => tap((new Goal)->forceFill(['user_id' => $this->f->user->id, 'brand_id' => $this->f->brand->id, 'name' => 'x', 'kind' => $kind,
            'metric' => 'followers', 'threshold' => 1, 'enabled' => false, 'social_account_id' => $account, 'last_value' => 8422942, 'last_period' => '2026-12-09', 'last_evaluated_at' => now()]))->save();
        [$brand, $channel] = [$make('milestone', null), $make('drop', $this->f->yt->id)];
        (require database_path('migrations/2026_12_22_190000_reset_brand_goal_observations.php'))->up();

        expect($brand->refresh()->only(['last_value', 'last_period', 'last_evaluated_at']))->toBe(['last_value' => null, 'last_period' => null, 'last_evaluated_at' => null])
            ->and($channel->refresh()->last_value)->toEqual(8422942);
    });

    test('los competidores de YouTube se ordenan sin puestos y los de Instagram los conservan', function () {
        $svc = app(CompetitorService::class);
        $youtube = $svc->comparison($this->f->user, $this->f->brand, '2026-12-01', '2026-12-07', 'followers', Network::YouTube);
        $instagram = $svc->comparison($this->f->user, $this->f->brand, '2026-12-01', '2026-12-07', 'followers', Network::Instagram);

        expect(array_unique(array_column($youtube['competitors'], 'rank')))->toBe([null])->and($youtube['own']['rank'])->toBeNull()
            ->and($instagram['competitors'][0]['rank'])->toBe(1);
        [$header, $row] = $svc->csvRows($youtube);
        expect($header)->not->toContain('Posición')->toContain('Nota')->and($row)->toHaveCount(count($header))->toContain($this->notice);
        [$header, $row] = $svc->csvRows($instagram);
        expect($header)->toContain('Posición')->not->toContain('Nota')->and($row)->toHaveCount(count($header));
    });
});
