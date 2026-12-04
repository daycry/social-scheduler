<?php

use App\Models\Studio\DesignExport;
use App\Services\Studio\StudioAvStore;
use App\Services\Studio\StudioDocumentMigration;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const FLAGS = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;

    private const COLUMNS = [
        'studio_designs' => ['kit_reference'],
        'studio_design_revisions' => ['kit_reference'],
        'studio_brand_kits' => ['font_ids', 'logos', 'watermark'],
        'studio_design_exports' => ['media_ids', 'options'],
        'sites' => ['draft', 'published'],
        'studio_ai_jobs' => ['output_media_ids'],
        'canva_jobs' => ['output_media_ids'],
        'media_assets' => ['origin'],
    ];

    private const LISTS = [
        'font_ids' => 'studio_fonts',
        'logos' => 'media_assets',
        'media' => 'media_assets',
        'media_ids' => 'media_assets',
        'output_media_ids' => 'media_assets',
    ];

    private const FIELDS = [
        'asset_id' => 'media_assets',
        'font_id' => 'studio_fonts',
        'logo_id' => 'media_assets',
        'media_id' => 'media_assets',
        'export_id' => 'studio_design_exports',
    ];

    private array $orphans = [];

    public function up(): void
    {
        $this->rewrite(toUuid: true);
    }

    public function down(): void
    {
        $this->rewrite(toUuid: false);
    }

    private function rewrite(bool $toUuid): void
    {
        $this->orphans = [];
        $restart = 'Se actualizaron las referencias del documento. Reintenta la exportación.';
        DB::transaction(function () use ($toUuid, $restart): void {
            foreach (self::COLUMNS as $table => $columns) {
                if (Schema::hasTable($table) && Schema::hasColumns($table, $columns)) {
                    $this->rewriteColumns($table, $columns, $toUuid);
                }
            }

            if (Schema::hasTable('studio_ai_jobs')) {
                $this->rewriteAiProvenance($toUuid);
            }

            $migration = app(StudioDocumentMigration::class);
            $migration->rewrite(['asset_id', 'font_id', '"dataset"'], function (stdClass $node) use ($toUuid): void {
                $this->rewriteNode($node, $toUuid, document: true);
            }, $restart);
            // Workspaces also contain render input metadata for documents using only implicit fonts.
            $migration->invalidateAvWorkspaces($restart, fn (array $metadata): bool => collect([
                ...($metadata['assets'] ?? []), ...($metadata['fonts'] ?? []),
            ])->contains(fn ($resource) => $toUuid ? ! Str::isUuid($resource['id'] ?? null) : Str::isUuid($resource['id'] ?? null)));
            DB::table('studio_av_workspaces')->whereIn('export_id', DB::table('studio_design_exports')->where('status', 'ready')->select('id'))
                ->update(['source_metadata' => null, 'plan' => null]);
        });
        foreach ($this->orphans as $table => $references) {
            foreach ($references as $reference) {
                Log::warning('studio.public_uuid.orphan_reference', ['table' => $table] + $reference);
            }
        }
    }

    private function rewriteColumns(string $table, array $columns, bool $toUuid): void
    {
        DB::table($table)->select(['id', ...$columns])->lockForUpdate()->chunkById(100, function ($rows) use ($table, $columns, $toUuid): void {
            foreach ($rows as $row) {
                $changes = [];
                foreach ($columns as $column) {
                    if ($row->$column === null) {
                        continue;
                    }
                    $value = json_decode($row->$column, flags: JSON_THROW_ON_ERROR);
                    $updated = json_encode($this->rewriteValue($value, $column, $toUuid), self::FLAGS);
                    if ($updated !== json_encode(json_decode($row->$column, flags: JSON_THROW_ON_ERROR), self::FLAGS)) {
                        $changes[$column] = $updated;
                    }
                }
                if ($changes === []) {
                    continue;
                }
                DB::table($table)->where('id', $row->id)->update($changes);
                if ($table === 'studio_design_exports' && isset($changes['options'])) {
                    $this->rehashOptions($row->id);
                }
            }
        });
    }

    private function rewriteAiProvenance(bool $toUuid): void
    {
        DB::table('media_assets')->where('source', 'ai')->whereNotNull('source_ref')->select(['id', 'source_ref'])
            ->lockForUpdate()->chunkById(100, function ($rows) use ($toUuid): void {
                foreach ($rows as $row) {
                    $metadata = json_decode($row->source_ref, flags: JSON_THROW_ON_ERROR);
                    if (! $metadata instanceof stdClass || ! isset($metadata->job)) {
                        continue;
                    }
                    $job = $this->reference('studio_ai_jobs', $metadata->job, $toUuid, discardMissing: true);
                    if ($job !== $metadata->job) {
                        if ($job === null) {
                            unset($metadata->job);
                        } else {
                            $metadata->job = $job;
                        }
                        DB::table('media_assets')->where('id', $row->id)->update(['source_ref' => json_encode($metadata, self::FLAGS)]);
                    }
                }
            });
    }

    private function rewriteValue(mixed $value, string $key, bool $toUuid): mixed
    {
        if (isset(self::LISTS[$key]) && is_array($value)) {
            $translated = [];
            foreach ($value as $id) {
                $reference = $this->reference(self::LISTS[$key], $id, $toUuid, discardMissing: true);
                if ($reference !== null || $id === null || $key === 'font_ids') {
                    $translated[] = $reference;
                }
            }

            return $translated;
        }
        if (is_array($value)) {
            return array_map(fn ($item) => $this->rewriteValue($item, '', $toUuid), $value);
        }
        if ($value instanceof stdClass) {
            if ($key === 'origin' && ($value->provider ?? null) === 'canva' && isset($value->job_id)) {
                $job = $this->reference('canva_jobs', $value->job_id, $toUuid, discardMissing: true);
                if ($job === null) {
                    unset($value->job_id);
                } else {
                    $value->job_id = $job;
                }
            }
            $this->rewriteNode($value, $toUuid);
            foreach ($value as $property => $child) {
                $value->$property = $this->rewriteValue($child, $property, $toUuid);
            }
        }

        return $value;
    }

    private function rewriteNode(stdClass $node, bool $toUuid, bool $document = false): void
    {
        foreach (self::FIELDS as $property => $table) {
            if (isset($node->$property)) {
                $reference = $this->reference($table, $node->$property, $toUuid, discardMissing: ! $document || $property !== 'asset_id');
                if ($reference === null && $property === 'font_id') {
                    unset($node->$property);
                } else {
                    $node->$property = $reference;
                }
            }
        }
        if (isset($node->dataset->id, $node->dataset->revision, $node->dataset->sha256)) {
            $node->dataset->id = $this->reference('studio_datasets', $node->dataset->id, $toUuid);
        }
    }

    private function reference(string $table, mixed $value, bool $toUuid, bool $discardMissing = false): int|string|null
    {
        if ($value === null) {
            return $value;
        }
        $source = $toUuid ? 'id' : 'uuid';
        $target = $toUuid ? 'uuid' : 'id';
        $legacy = is_int($value) || (is_string($value) && ctype_digit($value));
        if ($toUuid ? Str::isUuid($value) : is_int($value)) {
            $translated = DB::table($table)->where($target, $value)->value($target);
        } else {
            $translated = ($toUuid ? $legacy : Str::isUuid($value))
                ? DB::table($table)->where($source, $value)->value($target)
                : null;
        }
        if ($translated === null) {
            if ($discardMissing) {
                $key = json_encode($legacy ? (int) $value : $value, self::FLAGS);
                $this->orphans[$table][$key] ??= ['id' => $legacy ? (int) $value : $value, 'count' => 0];
                $this->orphans[$table][$key]['count']++;

                return null;
            }
            throw new RuntimeException("Referencia de Estudio sin correspondencia en {$table}.{$source}: ".json_encode($value, self::FLAGS));
        }

        return $toUuid ? $translated : (int) $translated;
    }

    private function rehashOptions(int $id): void
    {
        $export = DesignExport::withoutUserScope()->findOrFail($id);
        $state = $export->render_state;
        if (! isset($state['document_hash'])) {
            return;
        }
        $state['fingerprint'] = app(StudioAvStore::class)->fingerprint($export, $state['document_hash']);
        DB::table('studio_design_exports')->where('id', $id)->update(['render_state' => json_encode($state, self::FLAGS)]);
        DB::table('studio_av_workspaces')->where('export_id', $id)->update(['fingerprint' => $state['fingerprint']]);
    }
};
