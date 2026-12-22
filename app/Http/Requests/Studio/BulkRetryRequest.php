<?php

namespace App\Http\Requests\Studio;

use App\Mcp\Abilities;
use App\Services\Studio\Bulk\BulkInput;
use App\Services\Studio\Bulk\BulkRuns;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;

class BulkRetryRequest extends FormRequest
{
    /** Por la API, reintentar un lote que deja borradores necesita también el permiso de publicaciones. */
    public function authorize(BulkRuns $runs): Response
    {
        return ! $this->routeIs('api.*') || $this->user()->tokenCan(Abilities::POSTS_WRITE) || $runs->owned($this->user(), $this->route('run'))->publication === null
            ? Response::allow() : Response::deny('Falta el permiso '.Abilities::POSTS_WRITE.'.');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return BulkInput::retryRules();
    }
}
