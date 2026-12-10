<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SelectConnectionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $brand = $this->route('brand');
        abort_unless($this->user()->can('update', $brand), 404);

        return true;
    }

    public function rules(): array
    {
        return ['keys' => ['required', 'array', 'min:1'], 'keys.*' => ['string']];
    }
}
