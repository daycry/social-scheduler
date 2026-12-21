<?php

namespace App\Http\Requests\Studio;

use App\Services\Studio\Bulk\BulkInput;
use Illuminate\Foundation\Http\FormRequest;

class BulkPreviewRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return BulkInput::previewRules();
    }
}
