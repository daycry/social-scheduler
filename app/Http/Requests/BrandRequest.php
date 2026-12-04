<?php

namespace App\Http\Requests;

use App\Models\MediaAsset;
use App\Support\PublicId;
use Illuminate\Foundation\Http\FormRequest;

class BrandRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'timezone' => ['required', 'timezone:all'],
            // Solo imagenes LISTAS (status listo, no en proceso ni con error) del propio usuario.
            'avatar_media_id' => ['nullable', PublicId::FORMAT, PublicId::exists(MediaAsset::class, fn ($query) => $query->ownedBy($this->user()->id)->where('kind', 'image')->where('status', 'listo'))],
        ];
    }
}
