<?php

namespace App\Services;

use App\Analytics\Calculator;
use App\Analytics\Metric;
use App\Analytics\Period;
use App\Connectors\Network;
use App\Enums\Audience;
use App\Enums\PostStatus;
use App\Jobs\GenerateReport;
use App\Models\AccountSnapshot;
use App\Models\Brand;
use App\Models\Competitor;
use App\Models\PostTarget;
use App\Models\Report;
use App\Models\ReportTemplate;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Reports\PdfRenderer;
use App\Services\Reports\ReportBlocks;
use App\Services\Reports\TooManyActiveReports;
use App\Support\CsvWriter;
use App\Support\Ownership;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Informes por marca y rango de fechas (Fase 8). Reutiliza AnalyticsService (mismas reglas: `null` = "no
 * disponible", nunca 0) para armar un conjunto de datos unico que consumen el CSV y el PDF. Todo se resuelve
 * por el usuario indicado; los ficheros van al disco de media (`filesystems.media`) bajo `reports/{user_id}/`.
 */
class ReportService
{
    public const UNAVAILABLE = 'no disponible';

    /** Lo unico que ve el usuario cuando falla la generacion; el detalle va al log. */
    public const GENERIC_ERROR = 'No se pudo generar el informe. Inténtalo de nuevo.';

    public const STUCK_ERROR = 'El informe no se completó a tiempo. Genera uno nuevo.';

    public function __construct(
        private readonly AnalyticsService $analytics,
        private readonly PdfRenderer $pdf,
        private readonly CompetitorService $competitors,
        private readonly AdsService $ads,
    ) {}

    /**
     * Pide un informe (API v1 y MCP): valida el rango, la comparacion y los bloques (directos o los de una plantilla ya resuelta por el llamante,
     * que decide como responde un recurso ajeno) y lo encola SIN las redes que solo se gestionan desde la web. Devuelve su estado inicial, como `status()`.
     *
     * @param  array{format?: mixed, from?: mixed, to?: mixed, compare?: mixed, blocks?: mixed}  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException periodo no válido
     * @throws InvalidArgumentException comparacion, formato o bloques no validos
     * @throws TooManyActiveReports
     */
    public function request(User $user, Brand $brand, array $input, ?ReportTemplate $template = null, ?Period $period = null): array
    {
        $period ??= Period::fromInput($input, $brand->timezone);
        $compare = (string) (($input['compare'] ?? null) ?: 'none');
        $period->inputComparison($compare); // Valida el rango antes de encolar el informe.

        if ($template !== null && ($input['blocks'] ?? null) !== null) {
            throw new InvalidArgumentException('Usa template_id o blocks, no ambos.');
        }
        if ($template !== null && (int) $template->brand_id !== (int) $brand->id) {
            throw new InvalidArgumentException('La plantilla no es de esta marca.');
        }
        $blocks = $template !== null ? ReportBlocks::normalize($template->blocks) : (($input['blocks'] ?? null) !== null ? ReportBlocks::normalize($input['blocks']) : null);

        // Limite de informes en curso atomico (transaccion + bloqueo del usuario) dentro de `enqueue()`.
        [$report] = $this->enqueue($user, $brand, [(string) ($input['format'] ?? '')], $period, $compare, $blocks, audience: Audience::External);

        return [
            'id' => $report->uuid, 'status' => $report->status, 'brand_id' => $brand->uuid, 'brand_name' => $brand->name, 'format' => $report->format,
            'from' => $period->toArray()['from'], 'to' => $period->toArray()['to'],
            'blocks' => $report->blocks === null ? null : array_column($report->blocks, 'type'),
        ] + ExternalAccess::notice($user, $brand);
    }

    /**
     * Estado de un informe para la API v1 y el MCP y, si esta listo, su URL firmada de descarga (no exige sesion y caduca en unos minutos).
     * Un informe de la web que incluye redes que solo se gestionan desde ella es un 403.
     *
     * @return array<string, mixed>
     */
    public function status(Report $report): array
    {
        ExternalAccess::assertReport($report);
        $minutes = (int) config('reports.download_minutes', 5);
        $report->loadMissing('brand:id,uuid,name');

        return [
            'id' => $report->uuid,
            'brand_id' => $report->brand?->uuid,
            'brand_name' => $report->brand?->name,
            'format' => $report->format,
            'status' => $report->status,
            'from' => $report->from->format('Y-m-d'),
            'to' => $report->to->format('Y-m-d'),
            'blocks' => $report->blocks === null ? null : array_column($report->blocks, 'type'),
            'size' => $report->size,
            'error' => $report->error,
            'download_url' => $report->isReady() ? $report->signedDownloadUrl() : null,
            'download_expires_in_minutes' => $report->isReady() ? $minutes : null,
        ] + ($report->audience === Audience::External && $report->brand !== null ? ExternalAccess::notice($report->user, $report->brand) : []);
    }

    /**
     * Redes de la marca que faltan en cada informe pedido desde fuera de la web, para distinguirlo en la lista.
     *
     * @param  Collection<int, Report>  $reports
     * @return array<int, string> nombres por id de informe; no están los informes completos
     */
    public function excluded(User $user, Collection $reports): array
    {
        $reports = $reports->filter(fn (Report $r) => $r->audience !== Audience::Web);
        $networks = SocialAccount::ownedBy($user->id)->whereIn('brand_id', $reports->pluck('brand_id')->unique())->get(['brand_id', 'network'])->groupBy('brand_id');

        return $reports->mapWithKeys(fn (Report $r) => [$r->id => collect($r->audience->hiddenAmong($networks->get($r->brand_id, collect())->pluck('network')))
            ->map(fn (string $network) => Network::from($network)->label())->join(', ', ' y ')])->filter()->all();
    }

    /**
     * Crea los informes pendientes de los formatos pedidos respetando el limite de informes en curso de forma atomica
     * (transaccion + bloqueo de la fila del usuario) y encola su generacion en la cola `reports`.
     *
     * @param  list<string>  $formats
     * @param  ?list<array{type: string, title: ?string, text: ?string}>  $blocks  bloques del PDF ya normalizados (null = informe clasico)
     * @return list<Report>
     *
     * @throws TooManyActiveReports
     */
    public function enqueue(User $user, Brand $brand, array $formats, Period $period, string $compare = 'none', ?array $blocks = null, ?int $scheduleId = null, Audience $audience = Audience::Web): array
    {
        $formats = array_values(array_unique($formats));
        $max = (int) config('reports.max_active', 5);

        $reports = DB::transaction(function () use ($user, $brand, $formats, $period, $compare, $max, $blocks, $scheduleId, $audience) {
            User::query()->whereKey($user->id)->lockForUpdate()->first(); // serializa las altas del mismo usuario

            $active = Report::ownedBy($user->id)->active()->count();

            if ($active + count($formats) > $max) {
                throw new TooManyActiveReports;
            }

            return array_map(fn (string $format) => $this->create($user, $brand, $format, $period, $compare, $blocks, $scheduleId, $audience), $formats);
        });

        foreach ($reports as $report) {
            GenerateReport::dispatch($report->id);
        }

        return $reports;
    }

    /** Crea el registro pendiente (la generacion la hace el job `GenerateReport` en la cola `reports`). */
    public function create(User $user, Brand $brand, string $format, Period $period, string $compare = 'none', ?array $blocks = null, ?int $scheduleId = null, Audience $audience = Audience::Web): Report
    {
        if (! Ownership::matches($brand, $user)) {
            throw new InvalidArgumentException('La marca no pertenece al usuario.');
        }

        if (! in_array($format, Report::FORMATS, true)) {
            throw new InvalidArgumentException('Formato de informe no soportado.');
        }

        if (! in_array($compare, Period::COMPARE_MODES, true)) {
            throw new InvalidArgumentException('Modo de comparación no válido.');
        }

        $period->comparison($compare); // valida el rango de comparacion ya (lanza InvalidArgumentException)

        return Report::withoutUserScope()->create([
            'user_id' => $user->id, 'brand_id' => $brand->id, 'format' => $format,
            'from' => $period->from->format('Y-m-d'), 'to' => $period->to->format('Y-m-d'),
            'compare' => $compare, 'status' => Report::STATUS_PENDING,
            'blocks' => $format === 'pdf' ? $blocks : null, 'schedule_id' => $scheduleId, 'audience' => $audience,
        ]);
    }

    /** Genera el fichero, lo guarda en el disco de media y marca el informe `ready` (o `failed`). */
    public function generate(Report $report): Report
    {
        $reports = Report::ownedBy($report->user_id)->whereKey($report->id);
        if (! (clone $reports)->where('status', Report::STATUS_PENDING)->update(['status' => Report::STATUS_PROCESSING, 'source_account_ids' => '[]', 'error' => null])) {
            return $report;
        }

        try {
            $user = User::findOrFail($report->user_id);
            $brand = Brand::ownedBy($user->id)->findOrFail($report->brand_id);
            $period = Period::make($report->from->format('Y-m-d'), $report->to->format('Y-m-d'));
            $comparison = $period->comparison($report->compare);
            $blocks = $report->format === 'pdf' ? $report->blocks : null;
            // Los anuncios se piden a Meta: antes de la transaccion, que tiene bloqueadas las cuentas de la marca.
            $adsSource = in_array(ReportBlocks::ADS, array_column($blocks ?? [], 'type'), true) ? $this->ads->source($user, $brand)?->id : null;
            $ads = $adsSource === null ? null : $this->adsBlock($user, $brand, $period);
            $data = DB::transaction(function () use ($user, $brand, $period, $comparison, $report, $reports, $blocks, $ads, $adsSource) {
                $generations = ArtifactAccountSources::generations($user->id, $brand->id, lock: true);
                if ($ads !== null && $this->ads->source($user, $brand)?->id !== $adsSource) {
                    throw new RuntimeException('La conexión de Meta Ads cambió mientras se generaba el informe.');
                }
                $data = $this->dataset($user, $brand, $period, $comparison, $blocks, $ads, $report->audience);
                $sources = $this->reportSources($user, $brand, $report, $period, $comparison, $data);
                // Las lecturas del dataset comparten snapshot. Antes de registrar sus fuentes, contrasta la generación vigente.
                $current = ArtifactAccountSources::generations($user->id, $brand->id, lock: true);
                if ((clone $reports)->lockForUpdate()->first()?->status !== Report::STATUS_PROCESSING) {
                    return null;
                }
                foreach ($sources['source_account_ids'] as $id) {
                    if (! isset($current[$id], $generations[$id]) || $current[$id] !== $generations[$id]) {
                        $report->delete();
                        Log::notice('report.consent_changed', ['report_id' => $report->id]);

                        return null;
                    }
                }
                $report->forceFill($sources)->save();

                return $data;
            });
            if ($data === null) {
                return $report;
            }

            $content = $report->format === 'pdf' ? $this->pdf->render($data) : $this->csv($data);
            $path = sprintf('reports/%d/%d.%s', $user->id, $report->id, $report->format);

            DB::transaction(function () use ($reports, $content, $path, $report) {
                if ((clone $reports)->lockForUpdate()->first()?->status !== Report::STATUS_PROCESSING) {
                    return;
                }
                if (Storage::disk(config('filesystems.media'))->put($path, $content) === false) {
                    throw new RuntimeException("No se pudo escribir el informe en el disco ({$path}).");
                }

                $report->forceFill([
                    'status' => Report::STATUS_READY, 'path' => $path, 'size' => strlen($content), 'generated_at' => now(),
                ])->save();
            });
        } catch (\Throwable $e) {
            // El detalle (rutas, SQL, excepciones del render) va al log; el usuario solo ve un mensaje generico.
            Log::error('report.generate_failed', ['report_id' => $report->id, 'error' => $e->getMessage()]);
            report($e);
            (clone $reports)->where('status', Report::STATUS_PROCESSING)->update(['status' => Report::STATUS_FAILED, 'error' => self::GENERIC_ERROR]);
            $report = $report->fresh() ?? $report;
        }

        return $report;
    }

    /** Procedencia de los bloques que se escriben en el fichero, incluidos los dos periodos de comparación. */
    private function reportSources(User $user, Brand $brand, Report $report, Period $period, ?Period $comparison, array $data): array
    {
        $classic = $report->format === 'csv' || $report->blocks === null;
        $sections = $report->format === 'csv' ? PdfRenderer::SECTIONS : (array) config('reports.sections');
        $types = array_column($report->blocks ?? [], 'type');
        $metrics = $classic ? array_intersect(['summary', 'networks'], $sections) : array_intersect([ReportBlocks::KPIS, ReportBlocks::EVOLUTION], $types);
        $ids = collect();
        if ($metrics !== []) {
            $snapshots = AccountSnapshot::ownedBy($user->id)->where('brand_id', $brand->id)
                ->whereIn('network', array_column($data['networks'], 'value'))
                ->where(function ($dates) use ($period, $comparison) {
                    $dates->whereBetween('date', [$period->from->toDateString(), $period->to->toDateString()]);
                    if ($comparison !== null) {
                        $dates->orWhereBetween('date', [$comparison->from->toDateString(), $comparison->to->toDateString()]);
                    }
                });
            $ids = $snapshots->distinct()->pluck('social_account_id');
        }
        $posts = collect();
        if (in_array(ReportBlocks::TOP_POSTS, $classic ? $sections : $types, true)) {
            $posts = collect($data['networks'])->pluck('posts')->collapse()->pluck('id');
            $ids = $ids->concat(PostTarget::ownedBy($user->id)->whereIn('uuid', $posts)->distinct()->pluck('social_account_id'));
        }
        $competitorBlock = collect($data['blocks'] ?? [])->firstWhere('type', ReportBlocks::COMPETITORS);
        $competitorNetwork = $competitorBlock['data']['network'] ?? null;
        if ($competitorNetwork !== null) {
            $ids->push($this->competitors->queryAccount($user->id, $brand->id, network: Network::from($competitorNetwork))?->id);
            $ids = $ids->concat(Competitor::ownedBy($user->id)->where('brand_id', $brand->id)
                ->where('network', $competitorNetwork)->pluck('social_account_id'));
        }
        if (in_array(ReportBlocks::ADS, $types, true)) {
            $ids->push($this->ads->source($user, $brand)?->id);
        }

        return [
            'source_account_ids' => $ids->filter()->unique()->sort()->values()->all(),
            'highlight_target_uuids' => $posts->values()->all(),
            'competitor_network' => $competitorNetwork,
        ];
    }

    /**
     * Conjunto de datos del informe: resumen (tarjetas con comparacion), desglose por red y publicaciones destacadas.
     *
     * @param  ?array<string, mixed>  $ads  bloque de anuncios ya pedido a Meta; sin el, se pide aqui
     * @return array<string, mixed>
     */
    public function dataset(User $user, Brand $brand, Period $period, ?Period $compare = null, ?array $blocks = null, ?array $ads = null, Audience $audience = Audience::Web): array
    {
        // El resumen decide las redes de todo el informe: sus totales, el desglose y las publicaciones destacadas.
        $summary = $this->analytics->summary($user, $brand, $period, $compare, audience: $audience);
        $top = $this->topPosts($user, $brand, $period, max(1, (int) config('reports.top_posts', 5)));
        $channels = $this->analytics->channels($user, $brand, $period, $compare, audience: $audience);
        $networks = [];
        $notes = [];

        // Una entrada por red y, si sus cifras van solas, una por cuenta.
        $sections = collect($summary['networks'])->flatMap(fn (array $n) => Network::from($n['value'])->standsAlone()
            ? array_map(fn (array $c) => ['value' => $n['value'], 'label' => $c['label'], 'notice' => $c['notice'], 'account' => $c['id'], 'top' => $c['id']],
                array_values(array_filter($channels, fn (array $c) => $c['network'] === $n['value'])))
            : [['value' => $n['value'], 'label' => $n['label'], 'notice' => null, 'account' => null, 'top' => $n['value']]]);

        foreach ($sections as $n) {
            $detail = $this->analytics->network($user, $brand, Network::from($n['value']), $period, $compare, account: $n['account']);

            foreach ($detail['metrics'] as $m) {
                if (! $m['available']) {
                    $notes[] = ['network' => $n['label'], 'metric' => $m['label']];
                }
            }

            $networks[] = [
                'value' => $n['value'], 'label' => $n['label'], 'notice' => $n['notice'], 'accounts' => $detail['accounts'],
                'metrics' => $detail['metrics'],
                'engagement_rate' => $detail['kpis']['engagement_rate'],
                'posts' => $top[$n['top']] ?? [],
            ];
        }

        $data = [
            'brand' => ['id' => $brand->uuid, 'name' => $brand->name],
            'period' => $summary['period'],
            'comparison' => $summary['comparison'],
            'generated_at' => now()->toIso8601String(),
            'cards' => $summary['cards'],
            'timeline' => $this->timeline($summary['cards']),
            // ¿Lleva totales? No, si la marca solo tiene cuentas que van aparte.
            'combined' => $channels === [] || collect($summary['networks'])->contains(fn (array $n) => ! Network::from($n['value'])->standsAlone()),
            'channels' => array_map(fn (array $c) => $c + ['timeline' => $this->timeline($c['cards'])], $channels),
            'networks' => $networks,
            'notes' => $notes,
        ];

        if ($blocks !== null) {
            $data['blocks'] = $this->resolveBlocks($user, $brand, $period, $blocks, $ads);
        }

        return $data;
    }

    /**
     * Datos de cada bloque, en el orden elegido. Competidores y Ads se piden SOLO si el bloque esta presente y siempre
     * con la marca del informe (nunca otra del usuario); los estados «no disponible» se muestran, no se rellenan.
     *
     * @param  list<array{type: string, title: ?string, text: ?string}>  $blocks
     * @param  ?array<string, mixed>  $ads
     * @return list<array<string, mixed>>
     */
    private function resolveBlocks(User $user, Brand $brand, Period $period, array $blocks, ?array $ads): array
    {
        $memo = ['a' => $ads]; // un bloque repetido no vuelve a pedir competidores ni Ads en el mismo informe

        return array_map(function (array $b) use ($user, $brand, $period, &$memo) {
            $payload = match ($b['type']) {
                ReportBlocks::COMPETITORS => $memo['c'] ??= $this->competitorsBlock($user, $brand, $period),
                ReportBlocks::ADS => $memo['a'] ??= $this->adsBlock($user, $brand, $period),
                default => [],
            };

            return $b + ['data' => $payload];
        }, $blocks);
    }

    /** @return array<string, mixed> */
    private function competitorsBlock(User $user, Brand $brand, Period $period): array
    {
        $network = Network::Instagram;
        $cmp = $this->competitors->comparison($user, $brand, $period->from->format('Y-m-d'), $period->to->format('Y-m-d'), network: $network);
        $pick = fn (array $r) => ['username' => $r['username'], 'followers_end' => $r['followers_end'], 'growth' => $r['growth'], 'growth_pct' => $r['growth_pct'], 'avg_interactions' => $r['avg_interactions'], 'rank' => $r['rank'] ?? null];

        return ['network' => $network->value, 'own' => $cmp['own'] ? $pick($cmp['own']) : null, 'competitors' => array_map($pick, $cmp['competitors'])];
    }

    /** @return array<string, mixed> */
    private function adsBlock(User $user, Brand $brand, Period $period): array
    {
        $days = $period->from->diffInDays($period->to) + 1;
        $window = $days;
        $o = $this->ads->overview($user, $brand, null, 30, [$period->from->format('Y-m-d'), $period->to->format('Y-m-d')]);

        return [
            'available' => $o['available'], 'message' => $o['message'], 'window_days' => $window,
            'account' => $o['selected']['name'] ?? null, 'currency' => $o['selected']['currency'] ?? null, 'totals' => $o['totals'],
            'campaigns' => array_map(fn (array $c) => ['name' => $c['name'], 'status' => $c['status'], 'insights' => $c['insights']], array_slice($o['campaigns'], 0, 10)),
        ];
    }

    /**
     * Mejores publicaciones del PERIODO completo por red (no solo las ultimas que muestra el dashboard): una unica
     * consulta con el ultimo snapshot de cada publicacion publicada en el periodo, para todas las redes a la vez;
     * se ordena por interacciones y se recorta a las `$limit` mejores por red. Se lee en streaming y solo se
     * retienen los candidatos del top, asi la memoria no depende del numero de publicaciones.
     *
     * Las cuentas cuyas cifras van solas (`Network::standsAlone()`) tienen su propia lista, con su uuid como clave.
     *
     * @return array<string, list<array<string, mixed>>> [red o uuid de la cuenta => publicaciones]
     */
    public function topPosts(User $user, Brand $brand, Period $period, int $limit): array
    {
        $groupByAccount = SocialAccount::ownedBy($user->id)->where('brand_id', $brand->id)
            ->where('status', '!=', SocialAccount::STATUS_DISCONNECTED)
            ->get(['id', 'uuid', 'network'])->mapWithKeys(fn (SocialAccount $a) => [$a->id => $a->network->standsAlone() ? $a->uuid : $a->network->value])->all();

        if ($groupByAccount === []) {
            return [];
        }

        $latest = DB::table('post_metric_snapshots')->selectRaw('post_target_id, MAX(date) as last_date')
            ->where('user_id', $user->id)->groupBy('post_target_id');

        // Los dias del periodo son de la zona de la marca (como en el dashboard), no UTC.
        [$from, $to] = $period->utcBounds($brand->timezone);

        $rows = DB::table('post_targets as t')
            ->join('post_metric_snapshots as s', 's.post_target_id', '=', 't.id')
            ->joinSub($latest, 'l', fn ($j) => $j->on('l.post_target_id', '=', 's.post_target_id')->on('l.last_date', '=', 's.date'))
            ->where('t.user_id', $user->id)
            ->whereIn('t.social_account_id', array_keys($groupByAccount))
            ->where('t.status', PostStatus::Published->value)
            ->where('t.published_at', '>=', $from)->where('t.published_at', '<', $to)
            ->select('t.id', 't.social_account_id', 't.published_at', 's.metrics')
            ->cursor();

        $candidates = [];

        foreach ($rows as $row) {
            $metrics = Metric::clean((array) json_decode((string) $row->metrics, true), Metric::POST);

            if (Metric::isEmpty($metrics)) {
                continue;
            }

            $group = $groupByAccount[$row->social_account_id];
            $candidates[$group][] = ['id' => (int) $row->id, 'metrics' => $metrics, 'published_at' => (string) $row->published_at];

            if (count($candidates[$group]) > $limit * 4) {
                $candidates[$group] = $this->rank($candidates[$group], $limit);
            }
        }

        $ranked = array_map(fn (array $list) => $this->rank($list, $limit), $candidates);
        $ids = [];

        foreach ($ranked as $list) {
            array_push($ids, ...array_column($list, 'id'));
        }

        $targets = $ids === [] ? collect() : PostTarget::withoutUserScope()
            ->with(['post' => fn ($q) => $q->withoutGlobalScopes()])->whereIn('id', $ids)->get()->keyBy('id');

        return array_map(fn (array $list) => array_map(function (array $c) use ($targets) {
            /** @var PostTarget $t */
            $t = $targets[$c['id']];

            return [
                'id' => $t->uuid,
                'text' => $t->effectiveText() ? mb_strimwidth((string) $t->effectiveText(), 0, 140, '...') : null, // texto efectivo del destino
                'content_type' => $t->content_type->value,
                'published_at' => $t->published_at?->toIso8601String(),
                'url' => $t->external_url,
                'metrics' => $c['metrics'],
                'has_data' => true,
                'engagement_rate' => Calculator::engagementRate($c['metrics'][Metric::INTERACTIONS], $c['metrics'][Metric::VIEWS]),
            ];
        }, $list), $ranked);
    }

    /**
     * Ordena por interacciones (las nulas al final), luego visualizaciones y fecha, y se queda con `$limit`.
     *
     * @param  list<array<string, mixed>>  $list
     * @return list<array<string, mixed>>
     */
    private function rank(array $list, int $limit): array
    {
        $key = fn (array $c) => [$c['metrics'][Metric::INTERACTIONS] ?? -1, $c['metrics'][Metric::VIEWS] ?? -1, $c['published_at'], $c['id']];

        usort($list, fn ($a, $b) => $key($b) <=> $key($a));

        return array_slice($list, 0, $limit);
    }

    /**
     * Serie de visualizaciones para el grafico del PDF; vacia si no hay dato. Los periodos largos se agregan por
     * semana para que las barras quepan en A4 (flujo: se suman los dias con dato).
     */
    private function timeline(array $cards): array
    {
        foreach ($cards as $c) {
            if ($c['key'] !== Metric::VIEWS || ! $c['available']) {
                continue;
            }

            $points = array_map(fn ($p) => ['date' => $p['date'], 'value' => $p['total']], $c['series']);
            $granularity = 'day';

            if (count($points) > (int) config('reports.chart_max_daily_points', 60)) {
                $granularity = 'week';
                $points = array_map(function (array $chunk) {
                    $values = array_filter(array_column($chunk, 'value'), fn ($v) => $v !== null);

                    return ['date' => $chunk[0]['date'], 'value' => $values === [] ? null : array_sum($values)];
                }, array_chunk($points, 7));
            }

            return ['label' => $c['label'], 'granularity' => $granularity, 'points' => $points];
        }

        return ['label' => null, 'granularity' => 'day', 'points' => []];
    }

    /**
     * CSV (UTF-8 con BOM para Excel) en formato largo. Separador y decimal segun `reports.csv_locale` (es: `;` y coma).
     * Las celdas de texto van SIEMPRE entre comillas y neutralizadas contra inyeccion de formulas (CWE-1236).
     * `anterior`/`variacion_pct` quedan vacios si no se pidio comparacion y valen "no disponible" si se pidio y no hay dato.
     */
    public function csv(array $data): string
    {
        $writer = CsvWriter::forConfiguredLocale();
        $cmp = $data['comparison'] !== null;
        $prev = fn (int|float|null $v) => $cmp ? $this->num($v) : '';

        $rows = [['seccion', 'red', 'elemento', 'metrica', 'fecha', 'valor', 'anterior', 'variacion_pct']];
        $rows[] = ['informe', '', $data['brand']['name'], 'periodo', $data['period']['from'].' / '.$data['period']['to'], '', '', ''];

        $all = lcfirst(Network::totalLabel(array_column($data['channels'], 'network')));
        foreach ($data['cards'] as $c) {
            $rows[] = ['resumen', $all, '', $c['label'], '', $this->num($c['total']), $prev($c['previous']), $prev($c['delta_pct'])];

            foreach ($c['by_network'] as $b) {
                $rows[] = ['resumen', $b['label'], '', $c['label'], '', $this->num($b['value']), $prev($b['previous']), $prev($b['delta_pct'])];
            }
        }

        foreach ($data['channels'] as $channel) {
            foreach ($channel['cards'] as $c) {
                $rows[] = ['resumen', $channel['label'], '', $c['label'], '', $this->num($c['total']), $prev($c['previous']), $prev($c['delta_pct'])];
            }
            $rows[] = ['nota', $channel['label'], $channel['notice'], '', '', '', '', ''];
        }

        foreach ($data['networks'] as $n) {
            foreach ($n['metrics'] as $m) {
                $rows[] = ['red', $n['label'], '', $m['label'], '', $this->num($m['total']), $prev($m['previous']), $prev($m['delta_pct'])];

                foreach ($m['series'] as $p) {
                    $rows[] = ['serie', $n['label'], '', $m['label'], $p['date'], $this->num($p['value']), '', ''];
                }
            }

            $rows[] = ['red', $n['label'], '', 'Tasa de interacción (%)', '', $this->num($n['engagement_rate']), '', ''];

            foreach ($n['posts'] as $p) {
                $date = substr((string) $p['published_at'], 0, 10);

                foreach ([Metric::VIEWS, Metric::REACH, Metric::INTERACTIONS] as $key) {
                    $rows[] = ['publicacion', $n['label'], (string) ($p['text'] ?? ''), $key, $date, $this->num($p['metrics'][$key] ?? null), '', ''];
                }

                $rows[] = ['publicacion', $n['label'], (string) ($p['text'] ?? ''), 'tasa_interaccion_pct', $date, $this->num($p['engagement_rate']), '', ''];
            }
        }

        foreach ($data['notes'] as $note) {
            $rows[] = ['nota', $note['network'], 'La API de la red no ofrece esta métrica', $note['metric'], '', self::UNAVAILABLE, '', ''];
        }

        $csv = CsvWriter::BOM;

        foreach ($rows as $row) {
            $csv .= $writer->line($row);
        }

        return $csv;
    }

    private function num(int|float|null $value): int|float|string
    {
        return $value ?? self::UNAVAILABLE;
    }
}
