<?php

namespace App\Http\Requests;

use App\Services\Media\ResourceLibrary;
use Illuminate\Foundation\Http\FormRequest;

/** Importación desde una fuente remota, con marca y carpeta de Recursos opcionales. */
abstract class ImportMediaRequest extends FormRequest
{
    abstract protected function sourceRules(): array;

    public function rules(): array
    {
        return $this->sourceRules() + ResourceLibrary::IMPORT_RULES;
    }

    /** @return array{brand_id: string, folder_id: ?string}|null 404 si la marca o la carpeta no son del usuario. */
    public function destination(): ?array
    {
        return app(ResourceLibrary::class)->importDestination($this->user(), $this->validated());
    }
}
