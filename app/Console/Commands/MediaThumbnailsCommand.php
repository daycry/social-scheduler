<?php

namespace App\Console\Commands;

use App\Jobs\GenerateMediaThumbnail;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\StudioAsset;
use Illuminate\Console\Command;

class MediaThumbnailsCommand extends Command
{
    protected $signature = 'media:thumbnails {--brand= : UUID de la marca} {--limit=100 : Máximo de archivos por ejecución}';

    protected $description = 'Encola en media miniaturas de imágenes y pósteres de vídeos históricos pendientes';

    public function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($limit === false) {
            $this->error('El límite debe ser un entero positivo.');

            return self::INVALID;
        }
        $query = MediaAsset::withoutUserScope()->where('status', MediaAsset::STATUS_READY)
            ->whereIn('kind', [MediaAsset::KIND_IMAGE, MediaAsset::KIND_VIDEO])->whereNull('thumbnail_etag');
        if ($this->option('brand') !== null) {
            $brand = Brand::withoutUserScope()->where('uuid', $this->option('brand'))->first();
            if ($brand === null) {
                $this->error('Marca desconocida.');

                return self::INVALID;
            }
            $query->where('user_id', $brand->user_id)->whereIn('id', StudioAsset::ownedBy($brand->user_id)
                ->where('brand_id', $brand->id)->select('media_asset_id'));
        }
        $ids = $query->orderBy('thumbnail_failed_at')->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            GenerateMediaThumbnail::dispatch($id);
        }
        $this->info("Archivos seleccionados: {$ids->count()}.");

        return self::SUCCESS;
    }
}
