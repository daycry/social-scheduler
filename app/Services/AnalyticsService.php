<?php

namespace App\Services;

use App\Analytics\Calculator;
use App\Analytics\ComparisonQuality;
use App\Analytics\DashboardSnapshotCache;
use App\Analytics\Metric;
use App\Analytics\MetricCoverage;
use App\Analytics\Period;
use App\Connectors\Network;
use App\Enums\Audience;
use App\Enums\PostStatus;
use App\Models\AccountSnapshot;
use App\Models\Brand;
use App\Models\PostMetricSnapshot;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use App\Models\User;
use App\Support\Ownership;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Capa de lectura de la analitica (T-35): convierte los snapshots en lo que muestran los dashboards sin acoplarse a
 * la version de cada API. Solo ve datos del usuario indicado (consultas explicitas por `user_id`).
 *
 * Reglas (ver Analytics\Calculator): `null` = "no disponible" y nunca se convierte en 0; flujos se suman, stocks
 * (seguidores) toman el ultimo valor conocido; no se inventan equivalencias entre redes: el total de una tarjeta
 * suma solo las redes que tienen dato y el desglose indica cuales no lo dan. Las redes cuyas cifras van solas
 * (`Network::standsAlone()`) no entran en ningun total: cada cuenta suya sale aparte en `channels()`.
 */
class AnalyticsService
{
    /** Tarjetas del Summary: [clave de metrica => etiqueta]. `views` sustituye a las impresiones retiradas por Meta. */
    public const CARDS = [
        Metric::FOLLOWERS => 'Seguidores',
        Metric::VIEWS => 'Visualizaciones',
        Metric::REACH => 'Alcance',
        Metric::INTERACTIONS => 'Interacciones',
    ];

    public const LABELS = [
        Metric::FOLLOWERS => 'Seguidores',
        Metric::FOLLOWERS_GAINED => 'Seguidores ganados',
        Metric::FOLLOWERS_LOST => 'Seguidores perdidos',
        Metric::VIEWS => 'Visualizaciones',
        Metric::REACH => 'Alcance',
        Metric::PROFILE_VIEWS => 'Visitas al perfil',
        Metric::ACCOUNTS_ENGAGED => 'Cuentas que interactuaron',
        Metric::INTERACTIONS => 'Interacciones',
        Metric::LIKES => 'Me gusta',
        Metric::COMMENTS => 'Comentarios',
        Metric::SHARES => 'Compartidos',
        Metric::SAVED => 'Guardados',
        Metric::WATCH_MINUTES => 'Minutos reproducidos',
        Metric::VIDEO_COUNT => 'Videos publicados',
        Metric::POST_COUNT => 'Publicaciones',
        Metric::CLICKS => 'Clics en enlaces',
    ];

    /** Metricas que cada red PUEDE ofrecer (las demas no se muestran en su pagina). Presentes pero sin dato = "no disponible". */
    public const SUPPORTED = [
        'instagram' => [Metric::FOLLOWERS, Metric::FOLLOWERS_GAINED, Metric::VIEWS, Metric::REACH, Metric::PROFILE_VIEWS, Metric::ACCOUNTS_ENGAGED, Metric::INTERACTIONS],
        'facebook' => [Metric::FOLLOWERS, Metric::VIEWS, Metric::INTERACTIONS],
        'youtube' => [Metric::FOLLOWERS, Metric::FOLLOWERS_GAINED, Metric::FOLLOWERS_LOST, Metric::VIEWS, Metric::WATCH_MINUTES, Metric::INTERACTIONS, Metric::LIKES, Metric::COMMENTS, Metric::SHARES, Metric::VIDEO_COUNT],
        'tiktok' => [Metric::FOLLOWERS, Metric::VIDEO_COUNT],
        // Solo stocks de cuenta; las interacciones llegan por publicacion. Sin visualizaciones ni alcance (null, nunca 0).
        'bluesky' => [Metric::FOLLOWERS, Metric::POST_COUNT],
        // Visitas al perfil (no visualizaciones: Threads no da `views` de cuenta, null y nunca 0) y los totales del dia.
        'threads' => [Metric::FOLLOWERS, Metric::PROFILE_VIEWS, Metric::INTERACTIONS, Metric::LIKES, Metric::COMMENTS, Metric::SHARES, Metric::CLICKS],
        // LinkedIn solo publica (T-18): sin lector de metricas, ninguna esta soportada (unsupported, null; nunca un 0 ni un no_data eterno).
        'linkedin' => [],
        // Pinterest (T-21): impresiones (views), interacciones y clics de salida; seguidores y pines del perfil. Sin alcance ni reacciones de cuenta.
        'pinterest' => [Metric::FOLLOWERS, Metric::VIEWS, Metric::INTERACTIONS, Metric::CLICKS, Metric::POST_COUNT],
        // Mastodon y Telegram solo publican (T-87): sin lector de metricas, ninguna esta soportada.
        'mastodon' => [],
        'telegram' => [],
    ];

    /** Publicaciones que lista la pagina de una red por defecto (las de mas interacciones); ver `social.analytics.dashboard_posts`. */
    public const MAX_POSTS = 50;

    /** Redes con al menos una cuenta conectada (no desconectada) en la marca. */
    public function connectedNetworks(User $user, Brand $brand): array
    {
        $this->assertOwns($user, $brand);

        return SocialAccount::ownedBy($user->id)->where('brand_id', $brand->id)
            ->where('status', '!=', SocialAccount::STATUS_DISCONNECTED)
            ->get()
            ->pipe($this->groupNetworks(...));
    }

    private function groupNetworks(Collection $accounts): array
    {
        return $accounts->groupBy(fn (SocialAccount $a) => $a->network->value)
            ->map(fn ($accounts, $network) => [
                'value' => $network,
                'label' => Network::from($network)->label(),
                'accounts' => $accounts->count(),
            ])
            ->sortBy('label')->values()->all();
    }

    /**
     * Resumen de la marca: una tarjeta por metrica con total, desglose por red y linea temporal. `networks` son todas las conectadas;
     * las tarjetas cuentan solo las que se pueden sumar.
     *
     * @return array<string, mixed>
     */
    public function summary(User $user, Brand $brand, Period $period, ?Period $compare = null, bool $cacheSnapshots = false, Audience $audience = Audience::Web): array
    {
        $this->assertOwns($user, $brand);
        $accounts = SocialAccount::ownedBy($user->id)->where('brand_id', $brand->id)->whereNotIn('network', $audience->hiddenNetworks())
            ->get(['id', 'network', 'status']);
        // Estas cuentas deciden que redes entran en los totales, las series y el desglose (y la clave de la cache de snapshots).
        $combined = $accounts->reject(fn (SocialAccount $a) => $a->network->standsAlone())->values();
        $read = fn (Period $p) => $this->snapshots($user, $brand, $p)->whereNotIn('network', Network::standaloneValues())->get();
        $compute = fn () => ['cards' => $this->cards($period, $compare, $combined, $read($period), $compare ? $read($compare) : null)];

        return [
            'period' => $period->toArray(),
            'comparison' => $compare?->toArray(),
            'networks' => $this->groupNetworks($accounts->where('status', '!=', SocialAccount::STATUS_DISCONNECTED)),
            'cards' => ($cacheSnapshots ? DashboardSnapshotCache::remember($user, $brand, $period, $compare, null, $combined, $compute) : $compute())['cards'],
        ];
    }

    /**
     * Las cuentas conectadas cuyas cifras van solas, cada una con sus propias tarjetas (solo las metricas que ofrece su red).
     *
     * @return list<array{id: string, name: string, username: ?string, network: string, label: string, notice: ?string, cards: list<array<string, mixed>>}>
     */
    public function channels(User $user, Brand $brand, Period $period, ?Period $compare = null, bool $cacheSnapshots = false, Audience $audience = Audience::Web): array
    {
        $this->assertOwns($user, $brand);

        $accounts = SocialAccount::ownedBy($user->id)->where('brand_id', $brand->id)
            ->whereIn('network', Network::standaloneValues())->whereNotIn('network', $audience->hiddenNetworks())
            ->where('status', '!=', SocialAccount::STATUS_DISCONNECTED)
            ->orderBy('name')->orderBy('id')->get(['id', 'uuid', 'name', 'username', 'network', 'status']);
        if ($accounts->isEmpty()) {
            return [];
        }

        // Una sola lectura para todas: las consultas no crecen con las cuentas.
        $compute = function () use ($user, $brand, $period, $compare, $accounts): array {
            $current = $this->snapshots($user, $brand, $period)->whereIn('network', Network::standaloneValues())->get();
            $previous = $compare ? $this->snapshots($user, $brand, $compare)->whereIn('network', Network::standaloneValues())->get() : null;

            return $accounts->mapWithKeys(fn (SocialAccount $a) => [$a->id => array_values(array_filter(
                $this->cards($period, $compare, collect([$a]), $current->where('social_account_id', $a->id), $previous?->where('social_account_id', $a->id)),
                fn (array $card) => in_array($card['key'], self::SUPPORTED[$a->network->value], true),
            ))])->all();
        };
        $cards = $cacheSnapshots ? DashboardSnapshotCache::remember($user, $brand, $period, $compare, null, $accounts, $compute, perAccount: true) : $compute();

        return $accounts->map(fn (SocialAccount $a) => [
            'id' => $a->uuid, 'name' => $a->name, 'username' => $a->username,
            'network' => $a->network->value, 'label' => self::channelLabel($a), 'notice' => $a->network->metricsNotice(),
            'cards' => $cards[$a->id],
        ])->values()->all();
    }

    /** Nombre de una cuenta cuyas cifras van solas: «YouTube · Mi canal». */
    public static function channelLabel(SocialAccount $account): string
    {
        return $account->network->label().' · '.$account->name;
    }

    /**
     * Tarjetas de unas cuentas que se suman entre si: las combinables de la marca o una sola que va aparte.
     *
     * @param  Collection<int, SocialAccount>  $coverageAccounts
     * @param  Collection<int, AccountSnapshot>  $snapshots
     * @param  ?Collection<int, AccountSnapshot>  $previousSnapshots  los del periodo de comparacion
     * @return list<array<string, mixed>>
     */
    private function cards(Period $period, ?Period $compare, Collection $coverageAccounts, Collection $snapshots, ?Collection $previousSnapshots): array
    {
        $networks = $this->groupNetworks($coverageAccounts->where('status', '!=', SocialAccount::STATUS_DISCONNECTED));
        $current = $this->series($snapshots);
        $previous = $previousSnapshots ? $this->series($previousSnapshots) : [];
        $dates = $period->dates();

        $cards = [];

        foreach (self::CARDS as $metric => $label) {
            $byNetwork = [];
            $timeline = array_fill_keys($dates, ['total' => null, 'values' => []]);
            $total = null;
            $prevTotal = null;

            foreach ($networks as $n) {
                $net = $n['value'];
                $accounts = $current[$net][$metric] ?? [];
                $series = $this->fill(Calculator::combine($accounts, $metric, $dates), $dates);
                $value = Calculator::totalAcross($accounts, $metric);
                $prev = $compare ? Calculator::totalAcross($previous[$net][$metric] ?? [], $metric) : null;
                $networkAccounts = $coverageAccounts->filter(fn ($a) => $a->network->value === $net);
                $metadata = MetricCoverage::forMetric($metric, $networkAccounts, $snapshots, $period);
                $previousMetadata = $compare ? MetricCoverage::forMetric($metric, $networkAccounts, $previousSnapshots, $compare) : null;
                $quality = ComparisonQuality::forMetric($metric, $accounts, $previous[$net][$metric] ?? [], $metadata, $previousMetadata);

                $byNetwork[] = [
                    'network' => $net, 'label' => $n['label'], 'value' => $value, 'previous' => $prev,
                    'delta_pct' => ComparisonQuality::delta($value, $prev, $quality)['pct'], 'available' => $value !== null,
                    'comparison_quality' => $quality,
                ] + $metadata;

                $total = $value === null ? $total : ($total ?? 0) + $value;
                $prevTotal = $prev === null ? $prevTotal : ($prevTotal ?? 0) + $prev;

                foreach ($series as $date => $v) {
                    $timeline[$date]['values'][$net] = $v;
                    $timeline[$date]['total'] = $v === null ? $timeline[$date]['total'] : ($timeline[$date]['total'] ?? 0) + $v;
                }
            }

            $quality = ComparisonQuality::merge(array_column($byNetwork, 'comparison_quality'));
            $delta = ComparisonQuality::delta($total, $prevTotal, $quality);
            $cards[] = [
                'key' => $metric, 'label' => $label, 'kind' => in_array($metric, Metric::STOCKS, true) ? 'stock' : 'flow',
                'total' => $total, 'previous' => $compare ? $prevTotal : null, 'delta_abs' => $delta['abs'], 'delta_pct' => $delta['pct'],
                'available' => $total !== null, 'by_network' => $byNetwork,
                'comparison_quality' => $quality,
                'series' => collect($timeline)->map(fn ($row, $date) => ['date' => $date, 'total' => $row['total'], 'values' => $row['values']])->values()->all(),
            ] + MetricCoverage::merge($byNetwork);
        }

        return $cards;
    }

    /**
     * Pagina de una red: crecimiento, visibilidad, interacciones, KPIs derivados y publicaciones con sus metricas. Si las cifras de la red
     * van solas es la pagina de UNA cuenta: `$account` (uuid) o, si no es una de las conectadas, la primera; `account` dice cual.
     *
     * @return array<string, mixed>
     */
    public function network(User $user, Brand $brand, Network $network, Period $period, ?Period $compare = null, bool $cacheSnapshots = false, ?string $account = null): array
    {
        $this->assertOwns($user, $brand);

        $coverageAccounts = SocialAccount::ownedBy($user->id)->where('brand_id', $brand->id)->where('network', $network->value)
            ->orderBy('name')->get();
        $connected = $accounts = $coverageAccounts->where('status', '!=', SocialAccount::STATUS_DISCONNECTED)->values();
        $selected = [];
        if ($network->standsAlone()) {
            $channel = $connected->firstWhere('uuid', $account) ?? $connected->first();
            $coverageAccounts = $accounts = $connected->where('id', $channel?->id)->values();
            $selected = ['account' => $channel?->uuid];
        }
        $compute = fn () => $this->networkMetrics($user, $brand, $network, $period, $compare, $coverageAccounts, $accounts);
        $daily = $cacheSnapshots ? DashboardSnapshotCache::remember($user, $brand, $period, $compare, $network, $coverageAccounts, $compute) : $compute();
        $stats = $this->postStats($user, $brand, $accounts, $period);

        return [
            'network' => ['value' => $network->value, 'label' => $network->label()],
            'accounts' => $connected->map(fn (SocialAccount $a) => ['id' => $a->uuid, 'name' => $a->name, 'username' => $a->username, 'status' => $a->status])->all(),
            'period' => $period->toArray(),
            'comparison' => $compare?->toArray(),
            'growth' => $daily['growth'],
            'metrics' => $daily['metrics'],
            'kpis' => $daily['kpis'] + ['per_post' => $stats['kpis']],
            'posts' => $stats['posts'],
            'posts_total' => $stats['total'],
            'posts_limit' => $stats['limit'],
            'posts_truncated' => $stats['total'] > count($stats['posts']),
        ] + $selected;
    }

    private function networkMetrics(User $user, Brand $brand, Network $network, Period $period, ?Period $compare, Collection $coverageAccounts, Collection $accounts): array
    {
        $dates = $period->dates();
        // Solo se carga la red pedida (no las de toda la marca) y, si sus cifras van solas, solo la cuenta elegida.
        $read = fn (Period $p) => $this->snapshots($user, $brand, $p)->where('network', $network->value)
            ->when($network->standsAlone(), fn ($q) => $q->whereIn('social_account_id', $accounts->pluck('id')))->get();
        $snapshots = $read($period);
        $current = $this->series($snapshots)[$network->value] ?? [];
        $previousSnapshots = $compare ? $read($compare) : null;
        $previous = $previousSnapshots ? ($this->series($previousSnapshots)[$network->value] ?? []) : [];

        $metrics = [];
        $combined = [];

        foreach (self::SUPPORTED[$network->value] as $metric) {
            $combined[$metric] = $this->fill(Calculator::combine($current[$metric] ?? [], $metric, $dates), $dates);
            $total = Calculator::totalAcross($current[$metric] ?? [], $metric);
            $prev = $compare ? Calculator::totalAcross($previous[$metric] ?? [], $metric) : null;
            $metadata = MetricCoverage::forMetric($metric, $coverageAccounts, $snapshots, $period);
            $previousMetadata = $compare ? MetricCoverage::forMetric($metric, $coverageAccounts, $previousSnapshots, $compare) : null;
            $quality = ComparisonQuality::forMetric($metric, $current[$metric] ?? [], $previous[$metric] ?? [], $metadata, $previousMetadata);

            $metrics[] = [
                'key' => $metric, 'label' => self::LABELS[$metric], 'kind' => in_array($metric, Metric::STOCKS, true) ? 'stock' : 'flow',
                'total' => $total, 'previous' => $prev, 'delta_pct' => ComparisonQuality::delta($total, $prev, $quality)['pct'],
                'available' => $total !== null,
                'comparison_quality' => $quality,
                'series' => collect($combined[$metric])->map(fn ($v, $d) => ['date' => $d, 'value' => $v])->values()->all(),
            ] + $metadata;
        }

        $growthSeries = $current[Metric::FOLLOWERS] ?? [];
        $previousGrowthSeries = $previous[Metric::FOLLOWERS] ?? [];
        foreach ($accounts as $account) {
            $growthSeries[$account->id] ??= [];
            $previousGrowthSeries[$account->id] ??= [];
        }

        return [
            // Crecimiento = suma de la variacion de CADA cuenta entre su primer y ultimo dato del periodo (sin saltos por altas/bajas).
            'growth' => Calculator::growthAcross($growthSeries) + [
                'previous' => $compare ? Calculator::growthAcross($previousGrowthSeries) : null,
            ],
            'metrics' => $metrics,
            'kpis' => $this->dailyKpis($combined, $current),
        ];
    }

    /**
     * KPIs diarios calculados a partir de las series de cuenta.
     *
     * @param  array<string, array<string, int|float|null>>  $series  serie combinada por metrica
     * @param  array<string, array<int, array<string, int|float|null>>>  $accounts
     * @return array<string, mixed>
     */
    private function dailyKpis(array $series, array $accounts): array
    {
        $interactions = $series[Metric::INTERACTIONS] ?? [];
        $views = $series[Metric::VIEWS] ?? [];

        return [
            'per_day' => [
                'interactions' => Calculator::perDay($interactions),
                'views' => Calculator::perDay($views),
            ],
            'per_day_basis' => array_map(function (array $daily): array {
                $observed = count(array_filter($daily, fn ($value) => $value !== null));

                return ['basis' => 'days_with_data', 'observed_days' => $observed, 'requested_days' => count($daily), 'missing_days' => count($daily) - $observed];
            }, ['interactions' => $interactions, 'views' => $views]),
            'engagement_rate' => Calculator::engagementAcross($accounts[Metric::INTERACTIONS] ?? [], $accounts[Metric::VIEWS] ?? []),
        ];
    }

    /**
     * Publicaciones de la app publicadas en el periodo (dias de la zona de la marca) con su ultimo snapshot de metricas.
     * Los KPIs por publicacion se agregan en SQL sobre TODAS; la lista devuelve solo las `dashboard_posts` con mas
     * interacciones y `total` indica cuantas hay (para avisar de que se muestra un top N).
     *
     * @param  Collection<int, SocialAccount>  $accounts
     * @return array{kpis: array<string, mixed>, posts: list<array<string, mixed>>, total: int, limit: int}
     */
    private function postStats(User $user, Brand $brand, $accounts, Period $period): array
    {
        $limit = max(1, (int) config('social.analytics.dashboard_posts', self::MAX_POSTS));

        if ($accounts->isEmpty()) {
            return ['kpis' => ['posts' => 0, 'views' => null, 'interactions' => null, 'engagement_rate' => null], 'posts' => [], 'total' => 0, 'limit' => $limit];
        }

        [$from, $to] = $this->bounds($brand, $period);

        $query = fn (): Builder => self::withLatestSnapshot($this->publishedTargets($user, $accounts->pluck('id'), $from, $to), $user->id);

        $grammar = DB::connection((new PostTarget)->getConnectionName())->getQueryGrammar();
        // Un `null` JSON es "no disponible": NULLIF evita que MySQL lo lea como la cadena 'null' (que casteada seria 0).
        $num = fn (string $key): string => 'CAST(NULLIF('.$grammar->wrap('pm.metrics->'.$key).", 'null') AS DECIMAL(20,4))";
        $views = $num(Metric::VIEWS);
        $inter = $num(Metric::INTERACTIONS);

        $agg = $query()->selectRaw("COUNT(*) as total, AVG($views) as avg_views, AVG($inter) as avg_interactions, AVG(CASE WHEN $views > 0 AND $inter IS NOT NULL THEN $inter * 100.0 / $views END) as avg_engagement")->first();

        $targets = $query()
            ->with(['post' => fn ($q) => $q->withoutGlobalScopes()])
            ->select('post_targets.*', 'pm.metrics as latest_metrics')
            ->orderByRaw("($inter IS NULL) ASC")->orderByRaw("$inter DESC")->orderByDesc('post_targets.published_at')->orderByDesc('post_targets.id')
            ->limit($limit)->get();

        $posts = $targets->map(function (PostTarget $t) {
            $raw = $t->getAttribute('latest_metrics');
            $metrics = Metric::clean(is_string($raw) ? (json_decode($raw, true) ?: []) : (array) $raw, Metric::POST);

            return [
                'id' => $t->uuid,
                'text' => $t->effectiveText() ? mb_strimwidth((string) $t->effectiveText(), 0, 140, '...') : null, // texto efectivo del destino
                'content_type' => $t->content_type->value,
                'published_at' => $t->published_at?->toIso8601String(),
                'url' => $t->external_url,
                'metrics' => $metrics,
                'has_data' => ! Metric::isEmpty($metrics),
                'engagement_rate' => Calculator::engagementRate($metrics[Metric::INTERACTIONS], $metrics[Metric::VIEWS]),
            ];
        })->values()->all();

        $round = fn ($v) => $v === null ? null : round((float) $v, 2);
        $total = (int) ($agg->total ?? 0);

        return [
            'kpis' => [
                'posts' => $total,
                'views' => $round($agg->avg_views ?? null),
                'interactions' => $round($agg->avg_interactions ?? null),
                'engagement_rate' => $round($agg->avg_engagement ?? null),
            ],
            'posts' => $posts,
            'total' => $total,
            'limit' => $limit,
        ];
    }

    /**
     * Une cada destino con su ULTIMO snapshot de metricas (`pm.metrics`, `lm.last_date`). Pieza compartida entre el dashboard
     * (`postStats`) y el panel de campana (`CampaignAnalytics`): los dos deben leer el mismo "ultimo valor".
     *
     * La subconsulta `lm` (MAX(date) por destino) se ACOTA a los destinos de `$query` (los de la campana o los del dashboard
     * segun sus filtros): sin ello recorria TODOS los snapshots del usuario y su coste crecia con el historico (nunca se purga).
     * El resultado es el mismo, porque el join solo consulta `lm` por los destinos de `$query`.
     */
    public static function withLatestSnapshot(Builder $query, int $userId): Builder
    {
        $scope = (clone $query)->select('post_targets.id');

        return $query
            ->leftJoinSub(
                PostMetricSnapshot::ownedBy($userId)->whereIn('post_target_id', $scope)->selectRaw('post_target_id, MAX(date) as last_date')->groupBy('post_target_id'),
                'lm', 'lm.post_target_id', '=', 'post_targets.id',
            )
            ->leftJoin('post_metric_snapshots as pm', fn ($j) => $j->on('pm.post_target_id', '=', 'lm.post_target_id')->on('pm.date', '=', 'lm.last_date'));
    }

    /**
     * Publicaciones (destinos) publicadas en el periodo por una marca: las mismas que cuenta el panel (`kpis.posts`), con las cuentas no
     * desconectadas y los dias en la zona de la marca.
     */
    public function publishedCount(User $user, Brand $brand, Period $period, Audience $audience = Audience::Web): int
    {
        $this->assertOwns($user, $brand);
        $accounts = SocialAccount::ownedBy($user->id)->where('brand_id', $brand->id)->where('status', '!=', SocialAccount::STATUS_DISCONNECTED)
            ->whereNotIn('network', $audience->hiddenNetworks())->pluck('id');
        [$from, $to] = $this->bounds($brand, $period);

        return $this->publishedTargets($user, $accounts, $from, $to)->count();
    }

    /** Destinos publicados de esas cuentas con `published_at` en [desde, hasta). */
    private function publishedTargets(User $user, iterable $accountIds, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return PostTarget::ownedBy($user)
            ->whereIn('post_targets.social_account_id', $accountIds)
            ->where('post_targets.status', PostStatus::Published->value)
            ->where('post_targets.published_at', '>=', $from)->where('post_targets.published_at', '<', $to);
    }

    /**
     * Limites UTC [desde, hasta) del periodo: sus dias son dias de la zona horaria de la marca (una publicacion de las
     * 23:30 locales del ultimo dia pertenece al periodo aunque en UTC ya sea el dia siguiente).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function bounds(Brand $brand, Period $period): array
    {
        return $period->utcBounds($brand->timezone);
    }

    /** Snapshots de cuenta de la marca en el periodo; quien llama acota las redes o las cuentas. */
    private function snapshots(User $user, Brand $brand, Period $period): Builder
    {
        return AccountSnapshot::ownedBy($user->id)->where('brand_id', $brand->id)
            ->whereBetween('date', [$period->from->format('Y-m-d'), $period->to->format('Y-m-d')])
            ->select(['social_account_id', 'network', 'date', 'metrics', 'collected_at']);
    }

    /**
     * Series por red, metrica y CUENTA (se combinan despues segun sea flujo o stock).
     *
     * @param  Collection<int, AccountSnapshot>  $rows
     * @return array<string, array<string, array<int, array<string, int|float|null>>>> [red][metrica][cuenta] = [fecha => valor]
     */
    private function series(Collection $rows): array
    {
        $perAccount = [];

        foreach ($rows as $row) {
            $date = substr((string) $row->date, 0, 10);

            foreach (Metric::ACCOUNT as $metric) {
                $perAccount[$row->network->value][$metric][$row->social_account_id][$date] = $row->metrics[$metric] ?? null;
            }
        }

        $out = [];

        foreach ($perAccount as $network => $byMetric) {
            foreach ($byMetric as $metric => $byAccount) {
                foreach ($byAccount as $accountId => $series) {
                    ksort($series);
                    $out[$network][$metric][$accountId] = $series;
                }
            }
        }

        return $out;
    }

    /**
     * Completa la serie con todos los dias del periodo (`null` en los que no hay snapshot).
     *
     * @param  array<string, int|float|null>  $series
     * @param  list<string>  $dates
     * @return array<string, int|float|null>
     */
    private function fill(array $series, array $dates): array
    {
        $out = [];

        foreach ($dates as $d) {
            $out[$d] = $series[$d] ?? null;
        }

        return $out;
    }

    private function assertOwns(User $user, Brand $brand): void
    {
        if (! Ownership::matches($brand, $user)) {
            throw new InvalidArgumentException('La marca no pertenece al usuario.');
        }
    }
}
