<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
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
                    $uuids = $field === 'document' ? $this->assets($value) : array_filter(is_array($value) ? $value : [], fn ($id) => is_string($id) && Str::isUuid($id));
                    DB::table($target)->where($key, $row->id)->delete();
                    $normalized = array_unique(array_map('strtolower', $uuids));
                    foreach (array_chunk($normalized, 200) as $chunk) {
                        $ids = DB::table('media_assets')->where('user_id', $row->user_id)->whereIn('uuid', $chunk)->pluck('id');
                        if ($ids->isNotEmpty()) {
                            DB::table($target)->insert($ids->map(fn ($id) => [$key => $row->id, 'media_asset_id' => $id])->all());
                        }
                    }
                }
            });
        });
    }

    private function assets(mixed $document): array
    {
        $ids = [];
        if (is_array($document)) {
            array_walk_recursive($document, function ($value, $key) use (&$ids) {
                if ($key === 'asset_id' && is_string($value) && Str::isUuid($value)) {
                    $ids[] = $value;
                }
            });
        }

        return $ids;
    }

    public function down(): void
    {
        // Los enlaces derivados también incluyen escrituras posteriores al backfill.
    }
};
