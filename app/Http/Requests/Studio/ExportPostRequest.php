<?php

namespace App\Http\Requests\Studio;

use Illuminate\Foundation\Http\FormRequest;

class ExportPostRequest extends FormRequest
{
    public function validationData(): array
    {
        return ['payload' => $this->except('_token')];
    }

    public function rules(): array
    {
        $keys = $this->routeIs('api.*') ? 'text,targets' : 'text,targets,post_id';

        return ['payload' => ['array:'.$keys], 'payload.post_id' => ['sometimes', 'required', 'uuid'],
            'payload.text' => ['nullable', 'string', 'max:100000'], 'payload.targets' => ['sometimes', 'array']];
    }
}
