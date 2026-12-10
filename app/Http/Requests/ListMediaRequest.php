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
        return CursorPage::RULES + ['status' => ['nullable', Rule::in(MediaListing::STATUSES)], 'kind' => ['nullable', Rule::in(MediaListing::KINDS)]];
    }
}
