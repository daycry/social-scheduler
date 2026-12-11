<?php

namespace App\Http\Requests;

use App\Services\Media\ResourceLibrary;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResourceActionRequest extends FormRequest
{
    public static function actionRules(): array
    {
        return [
            'action' => ['required', Rule::in(ResourceLibrary::ACTIONS)],
            'folder_id' => ['required_if:action,move_folder,rename_folder,delete_folder', 'prohibited_unless:action,move_folder,rename_folder,delete_folder', 'uuid'],
            'media_id' => ['required_if:action,attach,move_media,rename_media', 'prohibited_unless:action,attach,move_media,rename_media', 'uuid'],
            'parent_id' => ['present_if:action,move_folder,move_media', 'prohibited_unless:action,create_folder,move_folder,move_media,attach', 'nullable', 'uuid'],
            'name' => ['required_if:action,create_folder,rename_folder,rename_media', 'prohibited_unless:action,create_folder,rename_folder,rename_media', 'string', Rule::when(fn ($input) => $input->action === 'rename_media', ResourceLibrary::FILE_NAME_RULES), Rule::when(fn ($input) => in_array($input->action, ['create_folder', 'rename_folder'], true), ResourceLibrary::FOLDER_NAME_RULES)],
            'confirmed' => ['sometimes', 'boolean'],
        ];
    }

    public function rules(): array
    {
        return self::actionRules();
    }
}
