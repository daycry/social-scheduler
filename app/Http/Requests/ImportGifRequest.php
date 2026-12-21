<?php

namespace App\Http\Requests;

use App\Services\Media\GiphyClient;

class ImportGifRequest extends ImportMediaRequest
{
    public function authorize(): bool
    {
        abort_unless(GiphyClient::configured(), 404);

        return true;
    }

    protected function sourceRules(): array
    {
        return ['url' => ['required', 'string', 'max:2048']];
    }
}
