<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ImportMediaUrlRequest extends FormRequest
{
    public function rules(): array
    {
        return ['url' => ['required', 'string', 'max:2048']];
    }
}
