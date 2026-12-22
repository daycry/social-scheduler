<?php

namespace App\Http\Requests\Studio;

use App\Support\CurrentBrand;
use App\Support\CursorPage;
use App\Support\PublicId;
use Illuminate\Foundation\Http\FormRequest;

/** Filtros del listado de diseños de una marca (web y API). */
class ListDesignsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        // Sin marca, la portada y la galería se abren vacías y no aplican filtros del listado de marca.
        if ($this->routeIs('studio.index', 'studio.templates.index') && CurrentBrand::brands($this)->isEmpty()) {
            return [];
        }

        return ['query' => ['nullable', 'string', 'max:120'], 'folder_id' => ['nullable', PublicId::FORMAT],
            'templates' => ['nullable', 'boolean'], 'archived' => ['nullable', 'boolean']] + CursorPage::RULES;
    }
}
