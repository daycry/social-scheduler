<?php

namespace App\Http\Requests;

use App\Services\MediaUploadService;

class CompleteMediaRequest extends MediaAssetRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->media());
    }

    public function rules(): array
    {
        return MediaUploadService::COMPLETE_RULES;
    }
}
