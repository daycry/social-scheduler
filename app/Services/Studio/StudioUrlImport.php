<?php

namespace App\Services\Studio;

use App\Models\User;
use App\Services\Media\ImportFailedException;
use App\Services\SafeRemoteFetcher;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

class StudioUrlImport
{
    private const DOWNLOAD_SECONDS = 30;

    private const SLOTS = 2;

    private const SLOT_TTL_SECONDS = 180;

    public function __construct(private readonly SafeRemoteFetcher $fetcher) {}

    /**
     * @template T
     *
     * @param  Closure(array{path: string, name: string, mime: ?string, size: int}): T  $register
     * @return T
     */
    public function run(User $user, string $url, int $maxBytes, Closure $register): mixed
    {
        for ($slot = 0; $slot < self::SLOTS; $slot++) {
            $lock = Cache::lock("studio.url-import.{$user->id}.{$slot}", self::SLOT_TTL_SECONDS);
            if (! $lock->get()) {
                continue;
            }

            try {
                try {
                    $file = $this->fetcher->fetch($url, $maxBytes, microtime(true) + self::DOWNLOAD_SECONDS);
                } catch (ImportFailedException $e) {
                    throw ValidationException::withMessages(['url' => [$e->getMessage()]]);
                }

                try {
                    return $register($file);
                } finally {
                    try {
                        unlink($file['path']);
                    } catch (Throwable $cleanup) {
                        report($cleanup);
                    }
                }
            } finally {
                $lock->release();
            }
        }

        abort(429, 'Ya tienes importaciones en curso; vuelve a intentarlo en unos segundos');
    }
}
