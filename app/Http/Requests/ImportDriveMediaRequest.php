<?php

namespace App\Http\Requests;

use App\Services\Media\DriveFileSource;
use Illuminate\Foundation\Http\FormRequest;

class ImportDriveMediaRequest extends FormRequest
{
    public function authorize(): bool
    {
        abort_unless(DriveFileSource::pickerConfigured(), 404);

        return true;
    }

    public function rules(): array
    {
        return [
            'file_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,128}$/'],
            'access_token' => ['required', 'string', 'max:4096'],
        ];
    }
}
