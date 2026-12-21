<?php

namespace App\Http\Requests\Auth;

use App\Rules\CurrentPassword;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class UpdatePasswordRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'current_password' => ['required', new CurrentPassword($this->user())],
            'password' => ['required', Password::defaults(), 'confirmed'],
            'revoke_access' => ['sometimes', 'boolean'],
        ];
    }
}
