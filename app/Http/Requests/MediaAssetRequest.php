<?php

namespace App\Http\Requests;

use App\Models\MediaAsset;
use App\Services\MediaListing;
use Illuminate\Foundation\Http\FormRequest;

abstract class MediaAssetRequest extends FormRequest
{
    private MediaAsset $media;

    protected function prepareForValidation(): void
    {
        $asset = $this->route('asset');
        $this->media = $asset instanceof MediaAsset ? $asset : app(MediaListing::class)->owned($this->user(), $asset);
    }

    public function media(): MediaAsset
    {
        return $this->media;
    }
}
