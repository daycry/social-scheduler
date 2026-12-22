<?php

namespace App\Http\Requests\Studio;

use Illuminate\Foundation\Http\FormRequest;

/** El contenido del diseño lo valida `StudioService::create`; aquí solo se decide si parte de un documento o de una plantilla de sistema. */
class StoreDesignApiRequest extends FormRequest
{
    public function rules(): array
    {
        return ['template' => ['sometimes', 'string', 'prohibits:document']];
    }

    public function messages(): array
    {
        return ['template.prohibits' => 'Envía template sin document.'];
    }
}
