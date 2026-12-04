<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Studio\StudioDataset;
use App\Services\Studio\StudioDatasetActions;
use App\Services\Studio\StudioDatasetInput;
use Illuminate\Http\Request;

final class StudioDatasetController extends Controller
{
    public function __construct(private readonly StudioDatasetActions $datasets) {}

    public function handle(Request $request)
    {
        $brand = Brand::ownedBy($request->user()->id)->where('uuid', $request->route('brand'))->firstOrFail();
        $datasetUuid = $request->route('dataset');
        $dataset = $datasetUuid === null ? null : StudioDataset::ownedBy($request->user()->id)
            ->where('brand_id', $brand->id)->where('uuid', $datasetUuid)->firstOrFail();
        $action = $request->route('dataset_action');
        $raw = $request->isJson() ? $request->getContent() : '';
        $emptyBody = $raw === '[]' && ($request->isMethod('GET') || in_array($action, ['archive', 'restore'], true));
        $input = $request->isJson() ? StudioDatasetInput::objectJson($emptyBody ? '{}' : ($raw ?: '{}'), 'body') : $request->all();
        $input = array_replace($request->query(), $input);
        if (! $request->is('api/*')) {
            unset($input['_token']);
        }
        if ($request->isJson() && $action === 'import') {
            StudioDatasetInput::fail('file', 'Import requires a multipart upload.');
        }
        if ($action === 'import') {
            StudioDatasetInput::keys($input, $dataset === null ? ['name', 'format', 'header', 'file'] : ['name', 'format', 'header', 'file', 'revision']);
        }
        if ($action === 'export') {
            $export = $this->datasets->export($request->user()->id, $brand->id, $dataset->id, $input);
            $mime = match ($export['format']) {
                'csv' => 'text/csv', 'tsv' => 'text/tab-separated-values', 'json' => 'application/json'
            };
            $headers = ['Content-Type' => $mime.'; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
            if ($export['format'] === 'json') {
                $headers['Content-Length'] = (string) $export['json_bytes'];
            }

            return response()->streamDownload(function () use ($export) {
                foreach ($export['chunks'] as $chunk) {
                    echo $chunk;
                }
            }, 'dataset-'.$datasetUuid.'-r'.$export['revision'].'.'.$export['format'], $headers);
        }
        $result = $this->datasets->execute($request->user()->id, $brand->id, $action, $dataset?->id, $input);

        return response()->json($result, $action === 'create' || ($action === 'import' && $dataset === null) ? 201 : 200, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'], StudioDatasetInput::JSON_FLAGS);
    }
}
