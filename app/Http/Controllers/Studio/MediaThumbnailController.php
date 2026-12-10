<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\MediaThumbnailRequest;
use App\Models\Brand;
use App\Services\Media\MediaThumbnails;
use App\Services\Studio\StudioAssets;
use Symfony\Component\HttpFoundation\Response;

class MediaThumbnailController extends Controller
{
    public function __invoke(MediaThumbnailRequest $request, Brand $brand, string $media, StudioAssets $assets, MediaThumbnails $thumbnails): Response
    {
        return $thumbnails->response($request, $assets->ownedByUuid($request->user(), $brand, $media));
    }
}
