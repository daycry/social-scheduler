<?php

namespace App\Jobs\Studio;

use App\Services\Studio\Bulk\BulkProcessor;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Una pasada de un lote. Se vuelve a encolar mientras quede trabajo; si se pierde, `studio:recover-bulk` lo retoma. */
class AdvanceStudioBulkRun implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** Segundos entre pasadas: lo que tarda en exportarse una imagen. */
    private const PAUSE = 5;

    public int $tries = 1;

    public int $timeout = 110;

    /** Segundos que el candado de unicidad sigue vivo aunque el job no llegue a ejecutarse. */
    public int $uniqueFor = 90;

    public function __construct(public readonly int $runId)
    {
        $this->onConnection(app()->runningUnitTests() ? config('queue.default') : 'database')
            ->onQueue((string) config('studio.thumbnail_queue', 'studio'));
    }

    public function uniqueId(): string
    {
        return 'studio-bulk:'.$this->runId;
    }

    public function handle(BulkProcessor $processor): void
    {
        if ($processor->advance($this->runId)) {
            self::dispatch($this->runId)->delay(self::PAUSE);
        }
    }
}
