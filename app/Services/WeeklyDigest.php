<?php

namespace App\Services;

use App\Analytics\Metric;
use App\Analytics\Period;
use App\Connectors\Network;
use App\Enums\Audience;
use App\Models\Brand;
use App\Models\ReportSchedule;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Ai\AiTask;
use App\Services\Ai\Prompts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Resumen semanal (T-86): para cada marca del usuario, las metricas de la semana anterior (lunes a domingo) frente a la previa, las
 * publicaciones publicadas y la mejor de la semana. No calcula nada por su cuenta: usa las mismas piezas que el panel y los informes
 * (`AnalyticsService::summary()` para las tarjetas y su comparacion, `ReportService::topPosts()` para la mejor publicacion,
 * `ReportSchedule::periodFor()` para la semana) y lo que no tiene dato sale «sin datos», nunca un 0 inventado.
 *
 * Zona horaria: `users` no tiene zona propia, asi que el resumen sale el lunes a `ReportSchedule::SEND_HOUR` en la zona de la MARCA MAS
 * ANTIGUA del usuario (su marca principal): la misma hora local que los informes programados. Esa misma zona fija la semana de todas
 * sus marcas, para que el resumen cuente una sola semana aunque las marcas tengan zonas distintas.
 *
 * Un usuario recibe como mucho un resumen por semana: `claim()` es un UPDATE condicionado sobre `users.weekly_digest_sent_for` (el lunes
 * local de la semana), asi dos pasadas, aunque sean simultaneas, no duplican el envio.
 */
class WeeklyDigest
{
    public const NO_DATA = 'sin datos';

    public const NO_COMPARISON = 'sin comparación';

    /** Tope del parrafo de IA que se acepta (caracteres): una respuesta mas larga se descarta entera, no se trunca. */
    public const AI_MAX_CHARS = 700;

    public function __construct(
        private readonly AnalyticsService $analytics,
        private readonly ReportService $reports,
        private readonly AiAssistant $ai,
    ) {}

    /** Zona de la marca principal (la mas antigua); `null` si el usuario no tiene marcas y no hay nada que resumir. */
    public function zoneFor(User $user): ?string
    {
        $brand = Brand::ownedBy($user->id)->orderBy('id')->first(['id', 'timezone']);

        return $brand === null ? null : $this->validZone($brand->timezone);
    }

    /** Lunes (Y-m-d, hora local) de la semana en curso si ya toca enviar: lunes desde las `SEND_HOUR` y hasta que acabe ese dia. */
    public function dueWeek(string $zone, CarbonImmutable $now): ?string
    {
        $local = $now->setTimezone($zone);

        return $local->isMonday() && $local->hour >= ReportSchedule::SEND_HOUR ? $local->format('Y-m-d') : null;
    }

    /** Reclama el envio de la semana: solo una pasada lo consigue, y solo si el usuario sigue con el resumen activado. */
    public function claim(User $user, string $week): bool
    {
        return User::query()->whereKey($user->id)->where('notify_weekly_digest', true)
            ->where(fn ($q) => $q->whereNull('weekly_digest_sent_for')->orWhere('weekly_digest_sent_for', '<', $week))
            ->update(['weekly_digest_sent_for' => $week]) === 1;
    }

    /** Devuelve el claim si el resumen no llego a entregarse: la siguiente pasada de la hora vuelve a probar. */
    public function release(User $user, string $week): void
    {
        User::query()->whereKey($user->id)->where('weekly_digest_sent_for', $week)->update(['weekly_digest_sent_for' => null]);
    }

    /** ¿Ya hay un aviso del resumen de esa semana? Distingue, tras un fallo del job, «no llego a entregarse» de «se entrego y fallo despues». */
    public function delivered(User $user, string $week): bool
    {
        return $user->notifications()->where('data->type', 'weekly_digest')->where('data->week', $week)->exists();
    }

    /**
     * @return array{week: string, period: array{from: string, to: string, label: string}, brands: list<array<string, mixed>>, ai: ?string, ai_excludes: list<string>}
     */
    public function build(User $user, string $zone, CarbonImmutable $now): array
    {
        $period = ReportSchedule::periodFor(ReportSchedule::WEEKLY, $zone, $now);
        $previous = $period->comparison('previous');
        $owned = Brand::ownedBy($user->id)->orderBy('name')->orderBy('id')->get();
        $brands = $owned->map(fn (Brand $brand) => $this->brand($user, $brand, $period, $previous))->all();
        $ai = $user->weekly_digest_ai ? $this->paragraph($user, $owned, $period, $previous) : null;

        return [
            'week' => $now->setTimezone($zone)->startOfWeek()->format('Y-m-d'),
            'period' => ['from' => $period->from->format('Y-m-d'), 'to' => $period->to->format('Y-m-d'), 'label' => $this->label($period)],
            'brands' => $brands,
            'ai' => $ai,
            // Las cifras del correo son completas y las del parrafo no: se dice cuales le faltan.
            'ai_excludes' => $ai === null ? [] : $this->hiddenNetworks($user, $owned),
        ];
    }

    /** @return array<string, mixed> */
    private function brand(User $user, Brand $brand, Period $period, ?Period $previous): array
    {
        $figures = $this->figures($user, $brand, $period, $previous, Audience::Web);
        $top = $this->reports->topPosts($user, $brand, $period, 1);
        $channels = array_map(fn (array $channel) => [
            'label' => $channel['label'], 'notice' => $channel['notice'], 'metrics' => $this->metrics($channel['cards']),
            'best' => isset($top[$channel['id']][0]) ? $this->post($channel['label'], $top[$channel['id']][0]) : null,
        ], $this->analytics->channels($user, $brand, $period, $previous));

        return [
            'id' => $brand->uuid, ...$figures,
            // Sin redes que sumar, el resumen de la marca son solo sus canales.
            'metrics' => $channels !== [] && ! collect($figures['metrics'])->contains('has_data', true) ? [] : $figures['metrics'],
            'has_data' => $figures['has_data'] || collect($channels)->pluck('metrics')->collapse()->contains('has_data', true),
            'channels' => $channels,
            'best' => $this->best($top),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $cards
     * @return list<array{label: string, value: string, change: string, has_data: bool}>
     */
    private function metrics(array $cards): array
    {
        return array_map(fn (array $card) => [
            'label' => $card['label'],
            'value' => $this->number($card['total']),
            'change' => $card['total'] === null ? self::NO_DATA : $this->change($card['delta_abs'], $card['delta_pct']),
            'has_data' => $card['total'] !== null,
        ], $cards);
    }

    /** @return array{name: string, has_data: bool, metrics: list<array<string, mixed>>, published: int} */
    private function figures(User $user, Brand $brand, Period $period, ?Period $previous, Audience $audience): array
    {
        $summary = $this->analytics->summary($user, $brand, $period, $previous, audience: $audience);
        $metrics = $this->metrics($summary['cards']);
        $published = $this->analytics->publishedCount($user, $brand, $period, $audience);

        return [
            'name' => $brand->name,
            'has_data' => $published > 0 || collect($metrics)->contains('has_data', true),
            'metrics' => $metrics,
            'published' => $published,
        ];
    }

    /**
     * La publicacion con mas interacciones de la semana entre las redes de la marca que se pueden comparar.
     *
     * @param  array<string, list<array<string, mixed>>>  $top  mejores publicaciones por red o cuenta (`ReportService::topPosts()`)
     * @return ?array{text: ?string, network: string, interactions: string, views: string}
     */
    private function best(array $top): ?array
    {
        $best = null;
        foreach ($top as $group => $posts) {
            $network = Network::tryFrom($group);
            if ($network === null) {
                continue; // lista de una cuenta cuyas cifras van solas: no compite con las demas redes
            }
            $post = $posts[0] ?? null;
            $score = $post['metrics'][Metric::INTERACTIONS] ?? -1;
            if ($post !== null && ($best === null || $score > $best['score'])) {
                $best = ['score' => $score, 'network' => $network, 'post' => $post];
            }
        }

        return $best === null ? null : $this->post($best['network']->label(), $best['post']);
    }

    /**
     * @param  array<string, mixed>  $post
     * @return array{text: ?string, network: string, interactions: string, views: string}
     */
    private function post(string $network, array $post): array
    {
        return [
            'text' => $post['text'],
            'network' => $network,
            'interactions' => $this->number($post['metrics'][Metric::INTERACTIONS] ?? null),
            'views' => $this->number($post['metrics'][Metric::VIEWS] ?? null),
        ];
    }

    /**
     * Parrafo opcional de IA con la politica de cuota unica de `AiAssistant::complete()`. Viaja SOLO lo agregado del resumen: nombres de marca
     * (sin correos, telefonos ni enlaces) y cifras, como DATOS dentro de un JSON; nada de textos de publicaciones ni de datos del usuario.
     * Se calcula de nuevo sin las redes que solo se gestionan desde la web: una marca que no tiene otras no viaja y, si no queda ninguna, no hay
     * llamada. Si la IA no esta configurada, falla o responde algo inservible, el resumen sale igual sin el parrafo.
     *
     * @param  Collection<int, Brand>  $owned
     */
    private function paragraph(User $user, Collection $owned, Period $period, ?Period $previous): ?string
    {
        if (! $this->ai->enabled()) {
            return null;
        }

        $networks = $this->networksByBrand($user, $owned);
        $brands = $owned->filter(fn (Brand $brand) => Audience::External->seesAny($networks[$brand->id] ?? []))
            ->map(fn (Brand $brand) => $this->figures($user, $brand, $period, $previous, Audience::External))->values()->all();
        if ($brands === []) {
            return null;
        }

        $data = array_map(fn (array $brand) => [
            'marca' => mb_substr($this->ai->redact((string) $brand['name']), 0, 120),
            'publicadas' => $brand['published'],
            'metricas' => $brand['has_data'] ? array_map(fn (array $m) => ['nombre' => $m['label'], 'valor' => $m['value'], 'cambio' => $m['change']], $brand['metrics']) : self::NO_DATA,
        ], $brands);

        try {
            $reply = $this->ai->complete($user, AiTask::Digest, 'digest', Prompts::for(AiTask::Digest), $data, 300);
        } catch (Throwable) {
            return null;
        }
        $text = $reply['text'] ?? null;

        return array_keys($reply) === ['text'] && is_string($text) && trim($text) !== '' && mb_strlen($text) <= self::AI_MAX_CHARS
            ? trim($text)
            : null;
    }

    /**
     * @param  Collection<int, Brand>  $owned
     * @return array<int, list<Network>> redes de las cuentas de cada marca que cuentan en sus cifras
     */
    private function networksByBrand(User $user, Collection $owned): array
    {
        return SocialAccount::ownedBy($user->id)->whereIn('brand_id', $owned->modelKeys())
            ->where('status', '!=', SocialAccount::STATUS_DISCONNECTED)->get(['brand_id', 'network'])
            ->groupBy('brand_id')->map(fn (Collection $accounts) => $accounts->pluck('network')->all())->all();
    }

    /**
     * @param  Collection<int, Brand>  $owned
     * @return list<string> nombres de las redes que cuentan en el correo y no en el parrafo
     */
    private function hiddenNetworks(User $user, Collection $owned): array
    {
        return array_map(fn (string $network) => Network::from($network)->label(),
            Audience::External->hiddenAmong(collect($this->networksByBrand($user, $owned))->flatten()));
    }

    private function change(int|float|null $abs, int|float|null $pct): string
    {
        if ($abs === null) {
            return self::NO_COMPARISON;
        }
        if ($pct === null) {
            return $this->signed($abs);
        }

        return $this->signed($pct, 1).' %';
    }

    private function signed(int|float $value, int $decimals = 0): string
    {
        return ($value > 0 ? '+' : ($value < 0 ? '−' : '')).number_format(abs($value), $decimals, ',', '.');
    }

    private function number(int|float|null $value): string
    {
        return $value === null ? self::NO_DATA : number_format($value, is_float($value) && floor($value) !== $value ? 1 : 0, ',', '.');
    }

    private function label(Period $period): string
    {
        $from = $period->from->locale('es');
        $to = $period->to->locale('es');

        return $from->format('Y-m') === $to->format('Y-m')
            ? $from->isoFormat('D').' – '.$to->isoFormat('D [de] MMMM [de] YYYY')
            : $from->isoFormat('D [de] MMM').' – '.$to->isoFormat('D [de] MMM [de] YYYY');
    }

    private function validZone(?string $zone): string
    {
        return in_array($zone, timezone_identifiers_list(), true) ? $zone : 'UTC';
    }
}
