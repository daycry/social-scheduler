<?php

namespace App\Http\Requests;

use Illuminate\Auth\Access\Response;

class ViewMediaThumbnailRequest extends MediaAssetRequest
{
    public function authorize(): Response
    {
        return $this->user()->can('view', $this->media()) ? Response::allow() : Response::denyAsNotFound();
    }

    public function rules(): array
    {
        return [];
    }
}
