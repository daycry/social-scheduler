<?php

namespace App\Http\Requests;

use App\Models\Brand;
use App\Services\SavedTextService;
use App\Support\PublicId;
use Illuminate\Foundation\Http\FormRequest;

/** Alta y edición de un texto guardado (C-01a). La marca, si se informa, debe ser del usuario. */
class SavedTextRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['brand_id' => ['nullable', PublicId::FORMAT, PublicId::exists(Brand::class, fn ($query) => $query->ownedBy($this->user()->id))]]
            + SavedTextService::rules($this->user()?->id);
    }

    public function attributes(): array
    {
        return ['kind' => 'tipo', 'title' => 'título', 'body' => 'texto', 'brand_id' => 'marca'];
    }
}
