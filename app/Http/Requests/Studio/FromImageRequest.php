<?php

namespace App\Http\Requests\Studio;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class FromImageRequest extends FormRequest
{
    protected function failedValidation(Validator $validator): void
    {
        if ($this->expectsJson()) {
            parent::failedValidation($validator);
        }
        throw new HttpResponseException(
            redirect()->route('studio.designs.index', $this->route('brand'))->with('error', $validator->errors()->first())
        );
    }

    public function rules(): array
    {
        return AttachAssetRequest::RULES + ['request_key' => ['nullable', 'string', 'max:120']];
    }
}
