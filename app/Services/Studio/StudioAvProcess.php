<?php

namespace App\Services\Studio;

use App\Models\MediaAsset;
use App\Models\Studio\DesignExport;
use App\Models\Studio\DesignRevision;
use App\Models\Studio\StudioAsset;
use App\Models\Studio\StudioAvLease;
use App\Models\Studio\StudioAvWorkspace;
use App\Models\Studio\StudioFont;
use App\Support\Ownership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

class StudioAvProcess
{
    public function __construct(private readonly StudioAvLeases $leases, private readonly StudioAvStore $store, private readonly StudioAvStorage $storage, private readonly StudioFonts $fonts) {}

    public function execute(StudioAvLease $lease, ?float $deadline = null): array
    {
        $deadline = min($deadline ?? microtime(true) + 85, microtime(true) + 85);

        return $this->storage->locked($lease->workspace_id, function (StudioAvWorkspace $workspace) use ($lease, $deadline) {
            $export = $this->leases->workingExport($lease);
            if (! in_array($lease->phase, ['plan', 'normalize', 'render', 'mix', 'assemble'], true)) {
                throw new StudioAvProcessFailed('invalid_request');
            }
            $document = DesignRevision::ownedBy($export->user_id)->where('design_id', $export->design_id)
                ->where('revision', $export->revision)->firstOrFail()->document;
            if (hash('sha256', json_encode($document, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)) !== $export->render_state['document_hash']) {
                throw new StudioAvProcessFailed('invalid_request');
            }
            $record = StudioAvWorkspace::withoutUserScope()->whereKey($workspace->id)->firstOrFail(['id', 'source_metadata']);
            $metadata = $record->source_metadata ?? $this->metadata($export, $document);
            $input = ['document' => $document, 'assets' => $this->phaseSources($metadata['assets']), 'fonts' => $this->phaseSources($metadata['fonts']), 'format' => $export->format,
                'options' => ['pageIds' => $export->pages, 'scale' => (float) ($export->options['scale'] ?? 1), 'quality' => (float) ($export->options['quality'] ?? 0.94)],
                'audioSources' => [], 'segments' => []];
            if ($lease->phase === 'mix') {
                $input['audioSources'] = $this->store->checkpoints($export, ['normalize'])->pluck('result')->values()->all();
            } elseif ($lease->phase === 'assemble') {
                $results = $this->store->checkpoints($export, ['render', 'mix']);
                $plan = StudioAvWorkspace::withoutUserScope()->whereKey($workspace->id)->firstOrFail(['id', 'plan'])->plan;
                for ($index = 0; $index < $plan['segmentCount']; $index++) {
                    $input['segments'][] = ['video' => $results->get('render:'.$index)?->result, 'audio' => $results->get('mix:'.$index)?->result];
                }
            }
            $directory = $this->storage->manifest($workspace, $lease->id, $input);
            try {
                $result = $this->runRuntimePhase($lease, $directory, $deadline);
                if ($record->source_metadata === null) {
                    DB::transaction(function () use ($lease, $record, $metadata): void {
                        $this->store->reserveSqliteWriter('studio_av_leases', $lease->id);
                        $this->leases->workingExport($lease);
                        $record->update(['source_metadata' => $metadata]);
                    });
                } else {
                    $this->leases->workingExport($lease);
                }

                return $result;
            } finally {
                $this->storage->removeManifest($workspace, $lease->id);
            }
        });
    }

    private function phaseSources(array $resources): array
    {
        // Lease items address private snapshot files by their relational key.
        return array_map(fn (array $resource) => $resource + ['index' => (int) pathinfo($resource['file'], PATHINFO_FILENAME)], $resources);
    }

    private function runRuntimePhase(StudioAvLease $lease, string $directory, float $deadline): array
    {
        $this->leases->workingExport($lease);
        $budget = (int) floor(($deadline - microtime(true)) * 1000);
        if ($budget < 100) {
            throw new StudioAvProcessFailed('phase_timeout');
        }
        $environment = ['STUDIO_NODE_BINARY' => config('studio.node', 'node'), 'STUDIO_AV_BUDGET_MS' => (string) $budget];
        if (filled($binary = config('media.ffmpeg'))) {
            $environment['STUDIO_FFMPEG_BINARY'] = $binary;
        }
        $process = Process::path(base_path())->timeout(min(92, (int) ceil($budget / 1000) + 6))
            ->env($environment)
            ->run([config('studio.python'), base_path('scripts/studio/av-runtime.py'), $directory, $lease->id, $lease->phase, (string) $lease->item]);
        $raw = $process->output();
        $output = strlen($raw) <= 8 * 1024 ** 2 ? json_decode($raw, true) : null;
        if (! $process->successful() || ($output['ok'] ?? null) !== true) {
            $code = $output['error_code'] ?? '';
            throw new StudioAvProcessFailed(in_array($code, ['phase_timeout', 'runtime_unavailable', 'missing_resource', 'plan_budget', 'output_budget', 'phase_cancelled'], true) ? $code : 'phase_failed');
        }
        $memory = $output['memory'] ?? [];
        if (($output['namespace'] ?? null) !== $lease->id || ($output['phase'] ?? null) !== $lease->phase || ($output['index'] ?? null) !== $lease->item
            || ! is_array($output['result'] ?? null) || ! is_int($memory['limit'] ?? null) || $memory['limit'] < 1 || $memory['limit'] > 3 * 1024 ** 3
            || ! in_array($memory['scope'] ?? null, ['job', 'cgroup-v2'], true)
            || ($memory['scope'] === 'job' && (($memory['kill_on_close'] ?? null) !== true || ($memory['breakaway'] ?? null) !== false))) {
            throw new StudioAvProcessFailed('runtime_unavailable');
        }

        return $output['result'] + ['runtime_memory' => array_intersect_key($memory, array_flip(['scope', 'limit', 'peak_commit', 'kill_on_close', 'breakaway']))];
    }

    private function metadata(DesignExport $export, array $document): array
    {
        $ids = [];
        $walk = function (array $elements) use (&$walk, &$ids): void {
            foreach ($elements as $element) {
                if (isset($element['asset_id'])) {
                    $ids[$element['asset_id']] = true;
                }
                if ($element['type'] === 'group') {
                    $walk($element['elements']);
                }
            }
        };
        foreach ($document['pages'] as $page) {
            $walk($page['elements']);
        }
        foreach ($document['timeline']['audio_tracks'] ?? [] as $track) {
            $ids[$track['asset_id']] = true;
        }
        $links = StudioAsset::ownedBy($export->user_id)->where('brand_id', $export->brand_id)
            ->whereHas('media', fn ($query) => $query->whereIn('uuid', array_keys($ids)))->with('media')->get();
        $assets = $links->map(fn ($link) => $link->media)->filter(fn ($asset) => Ownership::matches($asset, $export->user_id) && $asset->status === MediaAsset::STATUS_READY)
            ->sortBy('id')->map(fn ($asset) => ['id' => $asset->uuid] + $asset->only(['kind', 'mime', 'width', 'height', 'duration', 'audio_codec', 'size', 'fps', 'status']) + ['file' => 'assets/'.$asset->id.'.bin'])->values()->all();
        $fonts = StudioFont::ownedBy($export->user_id)->where('brand_id', $export->brand_id)->where('status', 'ready')
            ->whereIn('uuid', $this->fonts->resolvedIdsFromDocument($export->user_id, $export->brand_id, $document))->orderBy('id')->get()
            ->map(fn ($font) => ['id' => $font->uuid] + $font->only(['family', 'format', 'mime', 'size', 'sha256', 'style', 'weight', 'status', 'archived_at'])
                + ['file' => 'fonts/'.$font->id.'.woff2', 'css_family' => StudioFonts::cssFamily($font)])->all();

        return ['assets' => $assets, 'fonts' => $fonts];
    }
}
