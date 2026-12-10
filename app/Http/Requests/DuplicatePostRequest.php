<?php

namespace App\Http\Requests;

use App\Models\Brand;
use App\Support\PublicId;
use Illuminate\Foundation\Http\FormRequest;

class DuplicatePostRequest extends FormRequest
{
    protected $errorBag = 'duplicate';

    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('post'));
    }

    public function destination(): Brand
    {
        $uuid = $this->validated('brand_id');

        return $uuid === null ? $this->route('post')->brand : Brand::ownedBy($this->user())->where('uuid', $uuid)->firstOrFail();
    }

    public function rules(): array
    {
        return ['brand_id' => ['sometimes', 'required', PublicId::FORMAT]];
    }
}
