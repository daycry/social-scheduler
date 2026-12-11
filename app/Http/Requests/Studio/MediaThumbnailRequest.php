<?php

namespace App\Http\Requests\Studio;

use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;

class MediaThumbnailRequest extends FormRequest
{
    public function authorize(): Response
    {
        return $this->user()->can('view', $this->route('brand')) ? Response::allow() : Response::denyAsNotFound();
    }

    public function rules(): array
    {
        return [];
    }
}
