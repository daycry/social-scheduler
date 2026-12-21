<?php

namespace App\Console\Commands;

use App\Services\Studio\StudioExportRetention;
use Illuminate\Console\Command;

class PruneStudioExports extends Command
{
    protected $signature = 'studio:prune-exports';

    protected $description = 'Borra los ficheros de descarga caducados del Estudio y las carpetas de trabajo sin dueño';

    public function handle(StudioExportRetention $retention): int
    {
        ['expired' => $expired, 'removed' => $removed, 'deferred' => $deferred] = $retention->prune();
        $this->info("Descargas caducadas: {$expired}. Carpetas borradas: {$removed}. Aplazadas: {$deferred}.");

        return self::SUCCESS;
    }
}
