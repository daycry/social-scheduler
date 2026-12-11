<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Services\MediaListing;
use App\Services\Studio\StudioAudio;
use App\Services\Studio\StudioAudioProbeUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudioAudioController extends Controller
{
    public function __construct(private readonly StudioAudio $audio, private readonly MediaListing $media) {}

    public function store(Request $request, Brand $brand): JsonResponse
    {
        return response()->json($this->audio->start($request->user(), $brand, $request->all()), 201);
    }

    public function index(Request $request, Brand $brand): JsonResponse
    {
        return response()->json($this->audio->listing($request->user(), $brand, $request->only(['query', 'page', 'per_page'])));
    }

    public function show(Request $request, Brand $brand, string $media): JsonResponse
    {
        return response()->json(['asset' => $this->audio->present($brand, $this->audio->owned($request->user(), $brand, $this->media->owned($request->user(), $media)->id))]);
    }

    public function upload(Request $request, Brand $brand, string $media): JsonResponse
    {
        $stream = $request->getContent(true);
        try {
            $asset = $this->audio->uploadLocal($request->user(), $brand, $this->media->owned($request->user(), $media)->id, $stream);
        } catch (StudioAudioProbeUnavailable $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return response()->json(['asset' => $this->audio->present($brand, $asset)], $asset->isReady() ? 200 : 422);
    }

    public function complete(Request $request, Brand $brand, string $media): JsonResponse
    {
        try {
            $asset = $this->audio->complete($request->user(), $brand, $this->media->owned($request->user(), $media)->id, $request->all());
        } catch (StudioAudioProbeUnavailable $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json(['asset' => $this->audio->present($brand, $asset)], $asset->isReady() ? 200 : 422);
    }
}
