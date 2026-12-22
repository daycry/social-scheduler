<?php

namespace App\Http\Requests\Studio;

use App\Support\CursorPage;
use Illuminate\Foundation\Http\FormRequest;

class ListBulkRunsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return CursorPage::RULES;
    }
}
