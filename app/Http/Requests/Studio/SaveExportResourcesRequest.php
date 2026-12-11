<?php

namespace App\Http\Requests\Studio;

use Illuminate\Foundation\Http\FormRequest;

class SaveExportResourcesRequest extends FormRequest
{
    public function validationData(): array
    {
        return ['payload' => $this->except('_token')];
    }

    public function rules(): array
    {
        return ['payload' => ['array', 'size:0']];
    }
}
