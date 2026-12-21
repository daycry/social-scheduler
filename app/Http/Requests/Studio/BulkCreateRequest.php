<?php

namespace App\Http\Requests\Studio;

use App\Mcp\Abilities;
use App\Services\Studio\Bulk\BulkInput;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;

class BulkCreateRequest extends FormRequest
{
    /** Por la API, un lote que deja borradores necesita también el permiso de publicaciones. */
    public function authorize(): Response
    {
        return ! $this->routeIs('api.*') || $this->input('publication') === null || $this->user()->tokenCan(Abilities::POSTS_WRITE)
            ? Response::allow() : Response::deny('Falta el permiso '.Abilities::POSTS_WRITE.'.');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return BulkInput::createRules();
    }
}
