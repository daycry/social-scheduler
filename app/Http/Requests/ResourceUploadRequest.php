<?php

namespace App\Http\Requests;

use App\Services\Media\ResourceLibrary;

class ResourceUploadRequest extends StoreMediaRequest
{
    public function rules(): array
    {
        return ['name' => ResourceLibrary::FILE_NAME_RULES, 'folder_id' => ['nullable', 'uuid']] + parent::rules();
    }
}
