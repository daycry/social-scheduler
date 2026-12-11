<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\DB;

final class StudioResourceBackfill
{
    public function __construct(private DesignResourceIndex $index) {}

    public function run(): void
    {
        $this->populate('studio_designs', 'document', 'studio_design_resources', 'design_id');
        $this->populate('studio_design_revisions', 'document', 'studio_revision_resources', 'revision_id');
        $this->populate('studio_design_exports', 'media_ids', 'studio_export_resources', 'export_id');
    }

    private function populate(string $source, string $field, string $target, string $key): void
    {
        DB::table($source)->select('id')->chunkById(100, function ($batch) use ($source, $field, $target, $key) {
            DB::transaction(function () use ($batch, $source, $field, $target, $key) {
                $rows = DB::table($source)->whereIn('id', $batch->pluck('id'))->orderBy('id')->lockForUpdate()->get(['id', 'user_id', $field]);
                foreach ($rows as $row) {
                    $value = json_decode($row->$field ?? '', true);
                    $value = is_array($value) ? $value : [];
                    $ids = $field === 'document'
                        ? $this->index->documentMediaIds($row->user_id, $value)
                        : $this->index->mediaIds($row->user_id, $value);
                    DB::table($target)->where($key, $row->id)->delete();
                    foreach (array_chunk($ids, 200) as $chunk) {
                        DB::table($target)->insert(array_map(fn ($id) => [$key => $row->id, 'media_asset_id' => $id], $chunk));
                    }
                }
            });
        });
    }
}
