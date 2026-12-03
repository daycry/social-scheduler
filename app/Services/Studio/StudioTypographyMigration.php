<?php

namespace App\Services\Studio;

use App\Models\Studio\DesignExport;
use App\Models\Studio\StudioAvLease;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;
use RuntimeException;
use stdClass;

class StudioTypographyMigration
{
    public function rewrite(string $property, Closure $convert): void
    {
        $flags = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;
        foreach (['studio_designs', 'studio_design_revisions'] as $table) {
            DB::table($table)->select('id')->where('document', 'like', '%'.$property.'%')->chunkById(100, function ($rows) use ($table, $convert, $flags): void {
                foreach ($rows as $row) {
                    DB::transaction(function () use ($table, $row, $convert, $flags): void {
                        $query = DB::table($table)->where('id', $row->id);
                        $record = (clone $query)->lockForUpdate()->first();
                        if (! $record) {
                            return;
                        }
                        try {
                            $document = json_decode($record->document, flags: JSON_THROW_ON_ERROR);
                        } catch (JsonException $error) {
                            throw new RuntimeException("Invalid document JSON in $table id={$row->id}: ".$error->getMessage(), previous: $error);
                        }
                        if (! is_array($document) && ! $document instanceof stdClass) {
                            throw new RuntimeException("Invalid document structure in $table id={$row->id}");
                        }
                        $before = json_encode($document, $flags);
                        $this->visit($document, $convert);
                        $after = json_encode($document, $flags);
                        if ($before === $after) {
                            return;
                        }
                        $query->update(['document' => $after]);
                        if ($table === 'studio_design_revisions') {
                            $stored = json_encode(json_decode($query->value('document'), true, flags: JSON_THROW_ON_ERROR), $flags);
                            $original = json_encode(json_decode($record->document, true, flags: JSON_THROW_ON_ERROR), $flags);
                            $this->rehashExports($record, hash('sha256', $original), hash('sha256', $stored));
                        }
                    });
                }
            });
        }
        $this->invalidateAvWorkspaces();
        // Existing installations may already have the thumbnail migration that sorts after this one.
        if (Schema::hasColumn('studio_designs', 'thumbnail_revision')) {
            DB::table('studio_designs')->whereNotNull('thumbnail_revision')->update(['thumbnail_revision' => null]);
        }
    }

    private function visit(array|stdClass $node, Closure $convert): void
    {
        if ($node instanceof stdClass) {
            $convert($node);
        }
        foreach ($node as $child) {
            if (is_array($child) || $child instanceof stdClass) {
                $this->visit($child, $convert);
            }
        }
    }

    private function rehashExports(object $revision, string $before, string $after): void
    {
        $store = app(StudioAvStore::class);
        foreach (DesignExport::withoutUserScope()->where('design_id', $revision->design_id)->where('revision', $revision->revision)
            ->whereNotNull('render_state')->lockForUpdate()->get() as $export) {
            $state = $export->render_state;
            if (($state['document_hash'] ?? null) !== $before) {
                continue;
            }
            $state['document_hash'] = $after;
            $state['fingerprint'] = $store->fingerprint($export, $after);
            $export->timestamps = false;
            $export->update(['render_state' => $state]);
            DB::table('studio_av_workspaces')->where('export_id', $export->id)->update(['fingerprint' => $state['fingerprint']]);
        }
    }

    private function invalidateAvWorkspaces(): void
    {
        $store = app(StudioAvStore::class);
        $statuses = ['pending', 'processing', 'failed', 'cancelled'];
        DesignExport::withoutUserScope()->whereIn('format', ['mp4', 'gif'])->whereIn('status', $statuses)
            ->whereNotNull('render_state')->whereExists(fn ($query) => $query->selectRaw('1')->from('studio_av_workspaces')
            ->whereColumn('export_id', 'studio_design_exports.id')->whereNotNull('source_metadata'))
            ->select('id')->chunkById(100, function ($exports) use ($store, $statuses): void {
                foreach ($exports as $row) {
                    DB::transaction(function () use ($row, $store, $statuses): void {
                        $store->reserveSqliteWriter('studio_design_exports', $row->id);
                        $export = DesignExport::withoutUserScope()->whereIn('status', $statuses)->lockForUpdate()->find($row->id);
                        if (! $export) {
                            return;
                        }
                        $workspace = $store->workspace($export);
                        $workspace->update(['source_metadata' => null, 'plan' => null]);
                        // Retire old checkpoints and disk reservations through the usual workspace cleanup.
                        StudioAvLease::where('workspace_id', $workspace->id)->where('status', 'accepted')->update(['status' => 'invalid']);
                        $state = $export->render_state;
                        if ($state['lease'] !== null) {
                            StudioAvLease::whereKey($state['lease'])->where('status', 'running')->update(['status' => 'abandoned']);
                        }
                        $state['lease'] = null;
                        $state['reuse_generation'] = null;
                        $state['restart_render'] = true;
                        $changes = in_array($export->status, ['pending', 'processing'], true)
                            ? ['status' => 'failed', 'error' => 'Se actualizó el motor tipográfico; reintenta la exportación'] : [];
                        $store->saveState($export, $state, $changes);
                    });
                }
            });
    }
}
