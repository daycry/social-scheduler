<?php

namespace App\Http\Requests\Studio;

use App\Support\PublicId;
use Illuminate\Foundation\Http\FormRequest;

/** Carpeta destino de un diseño (`null` = fuera de toda carpeta). */
class MoveDesignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['folder_id' => ['present', 'nullable', PublicId::FORMAT]];
    }
}
