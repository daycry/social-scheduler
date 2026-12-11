<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use Illuminate\Support\Facades\DB;

final class DesignResourceIndex
{
    /** El llamante mantiene el bloqueo del diseño hasta confirmar la revisión. */
    public function replace(int $designId, array $mediaIds): void
    {
        DB::table('studio_design_resources')->where('design_id', $designId)->delete();
        foreach (array_chunk($mediaIds, 200) as $ids) {
            DB::table('studio_design_resources')->insert(array_map(fn ($id) => ['design_id' => $designId, 'media_asset_id' => $id], $ids));
        }
    }

    public function addRevision(int $revisionId, array $mediaIds): void
    {
        foreach (array_chunk($mediaIds, 200) as $ids) {
            DB::table('studio_revision_resources')->insert(array_map(fn ($id) => ['revision_id' => $revisionId, 'media_asset_id' => $id], $ids));
        }
    }

    /** Consulta el índice una vez para todos los UUID del lote. */
    public function protectedAssets(int $ownerId, array $uuids): array
    {
        return MediaAsset::ownedBy($ownerId)->whereIn('uuid', $uuids)
            ->whereIn('id', DB::table('studio_revision_resources')->select('media_asset_id'))
            ->pluck('uuid')->flip()->all();
    }
}
