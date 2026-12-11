<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use App\Services\Studio\StudioCollab;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DesignResourceIndex
{
    public function documentMediaIds(int $ownerId, array $document): array
    {
        return $this->mediaIds($ownerId, StudioCollab::assetIds($document));
    }

    public function mediaIds(int $ownerId, array $uuids): array
    {
        $valid = array_filter($uuids, fn ($id) => is_string($id) && Str::isUuid($id));
        $ids = [];
        foreach (array_chunk(array_unique(array_map('strtolower', $valid)), 200) as $chunk) {
            array_push($ids, ...DB::table('media_assets')->where('user_id', $ownerId)->whereIn('uuid', $chunk)->pluck('id')->all());
        }

        return $ids;
    }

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

    public function replaceRevision(int $revisionId, array $mediaIds): void
    {
        DB::table('studio_revision_resources')->where('revision_id', $revisionId)->delete();
        $this->addRevision($revisionId, $mediaIds);
    }

    /** Consulta el índice una vez para todos los UUID del lote. */
    public function protectedAssets(int $ownerId, array $uuids): array
    {
        $rows = MediaAsset::ownedBy($ownerId)->whereIn('media_assets.uuid', $uuids)
            ->join('studio_revision_resources as rr', 'rr.media_asset_id', '=', 'media_assets.id')
            ->join('studio_design_revisions as r', 'r.id', '=', 'rr.revision_id')
            ->join('studio_designs as d', 'd.id', '=', 'r.design_id')
            ->join('brands as b', 'b.id', '=', 'd.brand_id')
            ->select('media_assets.uuid')->selectRaw('min(case when d.deleted_at is not null and d.user_id = ? and r.user_id = ? and b.user_id = ? then d.name end) as archived', [$ownerId, $ownerId, $ownerId])
            ->groupBy('media_assets.uuid')->toBase()->get();

        return $rows->mapWithKeys(fn ($row) => [$row->uuid => $row->archived === null
            ? 'El archivo se usa en un diseño o su historial.'
            : "Está en el historial del diseño archivado «{$row->archived}». Restaura el diseño y sustituye el archivo si sigue en uso. Podrás borrarlo cuando caduquen las revisiones que lo usan."])->all();
    }
}
