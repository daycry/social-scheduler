<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ComposeResourcesRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_array($this->input('media_ids'))) {
            $this->merge(['media_ids' => ResourceBatchRequest::normalizeIds($this->input('media_ids'))]);
        }
    }

    public function rules(): array
    {
        return ['media_ids' => ['sometimes', ...ResourceBatchRequest::IDS], 'media_ids.*' => ResourceBatchRequest::ID];
    }
}
