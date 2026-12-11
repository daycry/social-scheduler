<?php

namespace App\Http\Requests\Studio;

use App\Support\PublicId;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDesignRequest extends FormRequest
{
    public function rules(): array
    {
        return ['folder_id' => ['nullable', PublicId::FORMAT]];
    }
}
