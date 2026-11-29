<?php

namespace App\Services\Studio\Ai;

use App\Models\User;
use App\Services\AiDailyQuota;
use App\Services\Media\UrlGuard;
use Carbon\CarbonImmutable;

/** Proveedores de imagen configurados (OpenAI, Google) y su cuota diaria por usuario. Una clave vacia deja el proveedor «no configurado». */
class AiProviders
{
    public function __construct(private readonly UrlGuard $guard, private readonly AiDailyQuota $quota) {}

    /** @var array<string, class-string<AbstractImageProvider>> */
    private const CLASSES = ['openai' => OpenAiImages::class, 'google' => GoogleImages::class];

    /** @return array<string, ImageProvider> todos los proveedores conocidos, configurados o no */
    public function all(): array
    {
        $providers = [];
        foreach (self::CLASSES as $id => $class) {
            $config = (array) config('studio.ai.providers.'.$id, []);
            $providers[$id] = new $class((string) ($config['key'] ?? ''), $config, $this->guard);
        }

        return $providers;
    }

    public function get(string $id): ?ImageProvider
    {
        return $this->all()[$id] ?? null;
    }

    public function anyConfigured(): bool
    {
        return array_filter($this->all(), fn (ImageProvider $p) => $p->configured()) !== [];
    }

    public function limit(User $user, string $provider): int
    {
        $override = config('studio.ai.user_limits.'.$user->id.'.'.$provider);

        return max(0, (int) ($override ?? config('studio.ai.providers.'.$provider.'.daily_limit', 20)));
    }

    /** @return array{text: int, images: array<string, int>, daily_limit: int, used: int, remaining: int} */
    public function usage(User $user, ?CarbonImmutable $at = null): array
    {
        return $this->quota->snapshot($user, $at);
    }

    /** Imágenes reservadas hoy con ese proveedor, incluidos los timeouts ambiguos. */
    public function used(User $user, string $provider): int
    {
        return $this->usage($user)['images'][$provider] ?? 0;
    }
}
