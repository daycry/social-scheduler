<?php

namespace App\Http\Requests\Auth;

use App\Rules\CurrentPassword;
use Illuminate\Foundation\Http\FormRequest;

/** Contraseña actual para confirmar la identidad (antes de una acción sensible) o para eliminar la cuenta. */
class ConfirmPasswordRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['password' => ['required', new CurrentPassword($this->user())]];
    }
}
