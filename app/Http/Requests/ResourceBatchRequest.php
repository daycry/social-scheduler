<?php

namespace App\Http\Requests;

use App\Support\PublicId;
use Illuminate\Foundation\Http\FormRequest;

class ResourceBatchRequest extends FormRequest
{
    public const IDS = ['required', 'array', 'list', 'min:1', 'max:50'];

    public const ID = ['required', PublicId::FORMAT, 'distinct:ignore_case'];

    public const OPERATIONS = ['move', 'attach', 'unlink', 'delete', 'compose'];

    public static function normalizeIds(array $ids): array
    {
        return array_map(fn ($value) => is_string($value) ? strtolower($value) : $value, $ids);
    }

    protected function prepareForValidation(): void
    {
        if (is_array($this->input('media_ids'))) {
            $this->merge(['media_ids' => ResourceBatchRequest::normalizeIds($this->input('media_ids'))]);
        }
    }

    public function rules(): array
    {
        return [
            'operation' => ['required', 'in:'.implode(',', self::OPERATIONS)],
            'media_ids' => self::IDS,
            'media_ids.*' => self::ID,
            'parent_id' => ['present_if:operation,move,attach', 'prohibited_unless:operation,move,attach', 'nullable', PublicId::FORMAT],
            'scope' => ['sometimes', 'in:folder,unclassified', 'prohibited_unless:operation,delete'],
        ];
    }
}
