<?php

namespace App\Http\Requests;

use App\Services\MediaListing;
use App\Support\CursorPage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListMediaRequest extends FormRequest
{
    public function rules(): array
    {
        return self::queryRules();
    }

    public static function queryRules(): array
    {
        return [
            'brand_id' => ['sometimes', 'uuid'],
            'context_kind' => ['sometimes', Rule::in(MediaListing::KINDS)],
            'scope' => ['sometimes', 'in:folder,unclassified,picker,studio'],
            'folder_id' => ['nullable', 'uuid'],
            'sort' => ['sometimes', 'in:recent,name'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'min_size' => ['nullable', 'integer', 'min:0'],
            'max_size' => ['nullable', 'integer', 'min:0'],
            'unused' => ['sometimes', 'boolean'],
            'origin' => ['sometimes', 'in:export'],
            'ids' => ['sometimes', 'array', 'max:50'],
            'ids.*' => ['uuid'],
            'search' => ['nullable', 'string', 'max:150'],
        ] + CursorPage::RULES + ['status' => ['nullable', Rule::in(MediaListing::STATUSES)], 'kind' => ['nullable', Rule::in(MediaListing::KINDS)]];
    }
}
