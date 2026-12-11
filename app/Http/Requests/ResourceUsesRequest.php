<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ResourceUsesRequest extends FormRequest
{
    public function rules(): array
    {
        return ['scope' => ['sometimes', 'in:folder,unclassified']];
    }
}
