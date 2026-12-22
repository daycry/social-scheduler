<?php

namespace App\Http\Requests;

use App\Services\PostWorkflowActions;
use Illuminate\Foundation\Http\FormRequest;

/** Reintento de una publicacion o de uno de sus destinos (web y API v1). La propiedad la comprueba `PostWorkflowActions`. */
class RetryPostRequest extends FormRequest
{
    public function rules(): array
    {
        return PostWorkflowActions::RETRY_RULES;
    }

    public function messages(): array
    {
        return PostWorkflowActions::RETRY_MESSAGES;
    }
}
