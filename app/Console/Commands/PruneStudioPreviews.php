<?php

namespace App\Console\Commands;

use App\Services\Studio\StudioPreviewFiles;
use Illuminate\Console\Command;

class PruneStudioPreviews extends Command
{
    protected $signature = 'studio:prune-previews';

    protected $description = 'Borra las vistas previas caducadas del Estudio y las carpetas de vistas previas y miniaturas que dejó un corte del worker';

    public function handle(StudioPreviewFiles $files): int
    {
        $this->info("Restos borrados: {$files->prune()}.");

        return self::SUCCESS;
    }
}
