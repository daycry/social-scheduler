<?php

namespace App\Http\Requests;

use App\Services\InboxService;
use Illuminate\Foundation\Http\FormRequest;

/** Poner o quitar una etiqueta de un comentario del buzón. */
class InboxLabelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['label' => ['required', 'string', 'max:'.InboxService::LABEL_MAX], 'remove' => ['nullable', 'boolean']];
    }

    public function attributes(): array
    {
        return ['label' => 'etiqueta'];
    }
}
