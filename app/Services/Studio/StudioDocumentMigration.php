<?php

namespace App\Services\Studio;

use App\Models\Studio\Design;
use App\Models\Studio\DesignExport;
use App\Models\Studio\StudioAvLease;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;
use RuntimeException;
use stdClass;

class StudioDocumentMigration
{
    private const RETRYABLE = ['pending', 'processing', 'failed', 'cancelled'];

    public function rewrite(array $properties, Closure $convert, string $restartMessage, bool $restartAll = false, bool $createRevision = false): void
    {
        $flags = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;
        $hasThumbnails = Schema::hasColumn('studio_designs', 'thumbnail_revision');
        // Rewrite history before appending checkpoints so each document is converted once.
        foreach (['studio_design_revisions', 'studio_designs'] as $table) {
            $current = $table === 'studio_designs';
            $refreshThumbnail = $current && $hasThumbnails && ! $restartAll;
            DB::table($table)->select('id')->where(function (Builder $query) use ($properties): void {
                foreach ($properties as $property) {
                    $query->orWhere('document', 'like', '%'.$property.'%');
                }
            })->chunkById(100, function ($rows) use ($table, $convert, $flags, $restartMessage, $restartAll, $refreshThumbnail, $current, $createRevision): void {
                foreach ($rows as $row) {
                    DB::transaction(function () use ($table, $row, $convert, $flags, $restartMessage, $restartAll, $refreshThumbnail, $current, $createRevision): void {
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
                        $changes = ['document' => $after];
                        if ($refreshThumbnail) {
                            $changes['thumbnail_revision'] = null;
                        }
                        if ($current && $createRevision) {
                            $design = (new Design)->newFromBuilder((array) $record);
                            app(StudioService::class)->saveRevision($design, array_replace($changes, ['document' => $document]));

                            return;
                        }
                        $query->update($changes);
                        if (! $current) {
                            $stored = json_encode(json_decode($query->value('document'), true, flags: JSON_THROW_ON_ERROR), $flags);
                            $original = json_encode(json_decode($record->document, true, flags: JSON_THROW_ON_ERROR), $flags);
                            $this->rehashExports($record, hash('sha256', $original), hash('sha256', $stored), $restartAll ? null : $restartMessage);
                        }
                    });
                }
            });
        }
        if ($restartAll) {
            $this->invalidateAvWorkspaces($restartMessage);
            if ($hasThumbnails) {
                DB::table('studio_designs')->whereNotNull('thumbnail_revision')->update(['thumbnail_revision' => null]);
            }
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

    private function rehashExports(object $revision, string $before, string $after, ?string $restartMessage): void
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
            if ($restartMessage !== null && in_array($export->status, self::RETRYABLE, true)
                && (isset($state['lease']) || DB::table('studio_av_workspaces')->where('export_id', $export->id)->whereNotNull('source_metadata')->exists())) {
                $this->restartExport($store, $export, $restartMessage);
            }
        }
    }

    private function invalidateAvWorkspaces(string $restartMessage): void
    {
        $store = app(StudioAvStore::class);
        DesignExport::withoutUserScope()->whereIn('format', ['mp4', 'gif'])->whereIn('status', self::RETRYABLE)
            ->whereNotNull('render_state')->whereExists(fn ($query) => $query->selectRaw('1')->from('studio_av_workspaces')
            ->whereColumn('export_id', 'studio_design_exports.id')->whereNotNull('source_metadata'))
            ->select('id')->chunkById(100, function ($exports) use ($store, $restartMessage): void {
                foreach ($exports as $row) {
                    DB::transaction(function () use ($row, $store, $restartMessage): void {
                        $store->reserveSqliteWriter('studio_design_exports', $row->id);
                        $export = DesignExport::withoutUserScope()->whereIn('status', self::RETRYABLE)->lockForUpdate()->find($row->id);
                        if ($export) {
                            $this->restartExport($store, $export, $restartMessage);
                        }
                    });
                }
            });
    }

    private function restartExport(StudioAvStore $store, DesignExport $export, string $message): void
    {
        $workspace = $store->workspace($export);
        $workspace->update(['source_metadata' => null, 'plan' => null]);
        // Retire checkpoints and disk reservations through the usual workspace cleanup.
        StudioAvLease::where('workspace_id', $workspace->id)->where('status', 'accepted')->update(['status' => 'invalid']);
        $state = $export->render_state;
        if ($state['lease'] !== null) {
            StudioAvLease::whereKey($state['lease'])->where('status', 'running')->update(['status' => 'abandoned']);
        }
        $state['lease'] = null;
        $state['reuse_generation'] = null;
        $state['restart_render'] = true;
        $changes = in_array($export->status, ['pending', 'processing'], true) ? ['status' => 'failed', 'error' => $message] : [];
        $store->saveState($export, $state, $changes);
    }
}
