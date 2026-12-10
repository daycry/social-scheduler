<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PostNotesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('post'));
    }

    public function rules(): array
    {
        return ['notes' => ['nullable', 'string', 'max:'.PostRequest::NOTES_MAX]];
    }
}
