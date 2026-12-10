<?php

namespace App\Http\Requests;

class DestroyMediaRequest extends MediaAssetRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('delete', $this->media());
    }

    public function rules(): array
    {
        return ['brand_id' => ['sometimes', 'required', 'uuid']];
    }
}
