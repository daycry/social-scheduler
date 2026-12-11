<?php

namespace App\Services\Studio;

use App\Models\Studio\DesignExport;
use App\Models\Studio\StudioAvLease;
use App\Models\Studio\StudioAvWorkspace;
use App\Services\Media\DesignResourceIndex;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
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
        $indexDesigns = Schema::hasTable('studio_design_resources');
        $indexRevisions = Schema::hasTable('studio_revision_resources');
        // Rewrite history before appending checkpoints so each document is converted once.
        foreach (['studio_design_revisions', 'studio_designs'] as $table) {
            $current = $table === 'studio_designs';
            $refreshThumbnail = $current && $hasThumbnails && ! $restartAll;
            DB::table($table)->select('id')->where(function (Builder $query) use ($properties): void {
                foreach ($properties as $property) {
                    $query->orWhere('document', 'like', '%'.$property.'%');
                }
            })->chunkById(100, function ($rows) use ($table, $convert, $flags, $restartMessage, $restartAll, $refreshThumbnail, $current, $createRevision, $indexDesigns, $indexRevisions): void {
                foreach ($rows as $row) {
                    DB::transaction(function () use ($table, $row, $convert, $flags, $restartMessage, $restartAll, $refreshThumbnail, $current, $createRevision, $indexDesigns, $indexRevisions): void {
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
                        $index = app(DesignResourceIndex::class);
                        $mediaIds = [];
                        if (($current && $indexDesigns) || ($indexRevisions && (! $current || $createRevision))) {
                            $mediaIds = $index->documentMediaIds($record->user_id, json_decode($after, true, flags: JSON_THROW_ON_ERROR));
                        }
                        if ($current && $indexDesigns) {
                            $index->replace($record->id, $mediaIds);
                        }
                        if ($current && $createRevision) {
                            $id = $this->checkpoint($query, $record, $changes);
                            if ($indexRevisions) {
                                $index->addRevision($id, $mediaIds);
                            }

                            return;
                        }
                        $query->update($changes);
                        if (! $current) {
                            if ($indexRevisions) {
                                $index->replaceRevision($record->id, $mediaIds);
                            }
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

    private function checkpoint(Builder $design, object $record, array $changes): int
    {
        $revision = $record->revision + 1;
        $design->update($changes + ['revision' => $revision, 'updated_at' => now()]);
        // Historical migrations may run before the UUID column exists or after it was rolled back.
        $usesUuid = Schema::hasColumn('studio_design_revisions', 'uuid');
        $id = DB::table('studio_design_revisions')->insertGetId([
            'design_id' => $record->id, 'user_id' => $record->user_id, 'author_id' => $record->user_id,
            'name' => $record->name, 'document' => $changes['document'], 'kit_reference' => $record->kit_reference,
            'revision' => $revision, 'created_at' => now(), 'updated_at' => now(),
        ] + ($usesUuid ? ['uuid' => (string) Str::uuid7()] : []));
        $previousId = DB::table('studio_design_revisions')->where('design_id', $record->id)
            ->where('revision', $record->revision)->value('id');
        DB::table('studio_font_usages')->insertUsing(['user_id', 'font_id', 'revision_id'],
            DB::table('studio_font_usages')->where('revision_id', $previousId)->select(['user_id', 'font_id'])->selectRaw('?', [$id]));

        return $id;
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

    public function invalidateAvWorkspaces(string $restartMessage, ?Closure $shouldRestart = null): void
    {
        $store = app(StudioAvStore::class);
        DesignExport::withoutUserScope()->whereIn('format', ['mp4', 'gif'])->whereIn('status', self::RETRYABLE)
            ->whereNotNull('render_state')->whereExists(fn ($query) => $query->selectRaw('1')->from('studio_av_workspaces')
            ->whereColumn('export_id', 'studio_design_exports.id')->whereNotNull('source_metadata'))
            ->select('id')->chunkById(100, function ($exports) use ($store, $restartMessage, $shouldRestart): void {
                foreach ($exports as $row) {
                    DB::transaction(function () use ($row, $store, $restartMessage, $shouldRestart): void {
                        $store->reserveSqliteWriter('studio_design_exports', $row->id);
                        $export = DesignExport::withoutUserScope()->whereIn('status', self::RETRYABLE)->lockForUpdate()->find($row->id);
                        if (! $export) {
                            return;
                        }
                        if ($shouldRestart !== null) {
                            $workspace = $store->workspace($export);
                            $metadata = StudioAvWorkspace::withoutUserScope()->whereKey($workspace->id)->firstOrFail(['source_metadata'])->source_metadata;
                            if (! $shouldRestart($metadata ?? [])) {
                                return;
                            }
                        }
                        $this->restartExport($store, $export, $restartMessage);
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
        if (isset($state['lease'])) {
            StudioAvLease::whereKey($state['lease'])->where('status', 'running')->update(['status' => 'abandoned']);
        }
        $state['lease'] = null;
        $state['reuse_generation'] = null;
        $state['restart_render'] = true;
        $changes = in_array($export->status, ['pending', 'processing'], true) ? ['status' => 'failed', 'error' => $message] : [];
        $store->saveState($export, $state, $changes);
    }
}
