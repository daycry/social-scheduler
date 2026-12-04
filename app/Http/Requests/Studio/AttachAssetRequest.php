<?php

namespace App\Http\Requests\Studio;

use App\Support\PublicId;
use Illuminate\Foundation\Http\FormRequest;

/** Archivo de la biblioteca que se anade como recurso de la marca. */
class AttachAssetRequest extends FormRequest
{
    public const RULES = ['media_id' => ['required', PublicId::FORMAT]];

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::RULES;
    }
}
