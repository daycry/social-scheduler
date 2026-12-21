<?php

namespace App\Http\Requests\Studio;

use App\Mcp\Abilities;
use App\Services\Studio\Bulk\BulkInput;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;

class BulkPreviewRequest extends FormRequest
{
    /** Por la API, revisar los borradores de un lote necesita también ver las cuentas conectadas. */
    public function authorize(): Response
    {
        return $this->input('publication') === null || $this->canSeeAccounts() ? Response::allow() : Response::deny('Falta el permiso '.Abilities::BRANDS_READ.'.');
    }

    public function canSeeAccounts(): bool
    {
        return ! $this->routeIs('api.*') || $this->user()->tokenCan(Abilities::BRANDS_READ);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return BulkInput::previewRules();
    }
}
