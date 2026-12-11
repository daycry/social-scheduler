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
            'scope' => ['sometimes', 'in:folder,unclassified,picker'],
            'folder_id' => ['nullable', 'uuid'],
            'sort' => ['sometimes', 'in:recent,name'],
            'search' => ['nullable', 'string', 'max:150'],
        ] + CursorPage::RULES + ['status' => ['nullable', Rule::in(MediaListing::STATUSES)], 'kind' => ['nullable', Rule::in(MediaListing::KINDS)]];
    }
}
