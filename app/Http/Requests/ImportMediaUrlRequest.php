<?php

namespace App\Http\Requests;

class ImportMediaUrlRequest extends ImportMediaRequest
{
    protected function sourceRules(): array
    {
        return ['url' => ['required', 'string', 'max:2048']];
    }
}
