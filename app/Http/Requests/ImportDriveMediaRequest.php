<?php

namespace App\Http\Requests;

use App\Services\Media\DriveFileSource;

class ImportDriveMediaRequest extends ImportMediaRequest
{
    public function authorize(): bool
    {
        abort_unless(DriveFileSource::pickerConfigured(), 404);

        return true;
    }

    protected function sourceRules(): array
    {
        return [
            'file_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,128}$/'],
            'access_token' => ['required', 'string', 'max:4096'],
        ];
    }
}
