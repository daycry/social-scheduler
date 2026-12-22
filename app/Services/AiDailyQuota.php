<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\Studio\StudioAiJob;
use App\Models\User;
use App\Support\DailyQuota;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Una unidad por petición de texto o por imagen pedida, siempre en el día UTC de la reserva. */
final class AiDailyQuota
{
    /** Peticiones de texto de toda la instalación. */
    public const GLOBAL_COUNTER = 'ai:global';

    public static function textCounter(User $user): string
    {
        return 'ai:'.$user->id;
    }

    /**
     * El consumo de imagen incluye los trabajos del día y lo transferido al borrar marcas.
     *
     * @return array{text: int, images: array<string, int>, daily_limit: int, used: int, remaining: int}
     */
    public function snapshot(User $user, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now('UTC');
        $text = DailyQuota::used(self::textCounter($user), $at->toDateString());
        $jobs = $this->countedJobs($user, $at)->groupBy('provider')->selectRaw('provider, SUM(count) AS units')->toBase();
        $deletedBrands = DB::table('studio_ai_deleted_brand_usage')->where('user_id', $user->id)
            ->where('usage_day', $at->toDateString())->select(['provider', 'units']);
        // Una sola lectura evita contar dos veces un trabajo transferido durante la consulta.
        $images = $jobs->unionAll($deletedBrands)->get()->groupBy('provider')
            ->map(fn ($rows) => (int) $rows->sum('units'))->all();
        $limit = max(0, (int) config('social.ai.shared_daily_limit', config('social.ai.daily_limit', 20)));
        $used = $text + array_sum($images);

        return ['text' => $text, 'images' => $images, 'daily_limit' => $limit, 'used' => $used, 'remaining' => max(0, $limit - $used)];
    }

    /**
     * Lee las reservas antes de que la FK borre los trabajos. El llamante mantiene
     * el candado del usuario. Los trabajos en curso se conservan por incertidumbre.
     *
     * @return array<string, int>
     */
    public function brandImageUsage(User $user, Brand $brand, CarbonImmutable $at): array
    {
        return $this->countedJobs($user, $at)->where('brand_id', $brand->id)->lockForUpdate()
            ->get(['provider', 'count'])->groupBy('provider')
            ->map(fn ($jobs) => (int) $jobs->sum('count'))->all();
    }

    /** @param array<string, int> $images */
    public function preserveDeletedBrandUsage(User $user, CarbonImmutable $at, array $images): void
    {
        $day = $at->toDateString();
        foreach ($images as $provider => $units) {
            $key = ['user_id' => $user->id, 'provider' => $provider];
            $table = DB::table('studio_ai_deleted_brand_usage');
            $prior = (int) (clone $table)->where($key)->where('usage_day', $day)->value('units');
            $table->updateOrInsert($key, ['usage_day' => $day, 'units' => $prior + $units]);
        }
    }

    /** @return Builder<StudioAiJob> */
    private function countedJobs(User $user, CarbonImmutable $at): Builder
    {
        $start = $at->startOfDay();

        return StudioAiJob::ownedBy($user)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $start->addDay())
            ->where(fn ($query) => $query->where('status', '!=', 'failed')->orWhere('error_code', 'timeout_ambiguous'));
    }

    /** @param array{text: int, remaining: int} $snapshot */
    public function textRemaining(array $snapshot): int
    {
        return max(0, min($snapshot['remaining'], (int) config('social.ai.daily_limit', 20) - $snapshot['text']));
    }
}
