<?php

namespace App\Console\Commands;

use App\Services\Studio\StudioPreviewFiles;
use App\Services\Studio\StudioThumbnails;
use Illuminate\Console\Command;

class PruneStudioPreviews extends Command
{
    protected $signature = 'studio:prune-previews';

    protected $description = 'Borra las vistas previas caducadas del Estudio, las miniaturas que ya no usa ningún diseño y las carpetas que dejó un corte del worker';

    public function handle(StudioPreviewFiles $files, StudioThumbnails $thumbnails): int
    {
        $this->info('Restos borrados: '.($files->prune() + $thumbnails->prune()).'.');

        return self::SUCCESS;
    }
}
