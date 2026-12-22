<?php

namespace App\Console\Commands;

use App\Jobs\Studio\AdvanceStudioBulkRun;
use App\Models\Studio\StudioBulkRun;
use Illuminate\Console\Command;

class RecoverStudioBulkRuns extends Command
{
    /** Un lote vivo se toca en cada pasada, cada pocos segundos. */
    private const STALLED_MINUTES = 3;

    protected $signature = 'studio:recover-bulk';

    protected $description = 'Requeue bulk design runs whose job was lost.';

    public function handle(): int
    {
        $runs = StudioBulkRun::withoutUserScope()->whereIn('status', StudioBulkRun::ACTIVE)->where('updated_at', '<', now()->subMinutes(self::STALLED_MINUTES))->pluck('id');
        $runs->each(fn (int $id) => AdvanceStudioBulkRun::dispatch($id));
        $this->line('Lotes reanudados: '.$runs->count());

        return self::SUCCESS;
    }
}
