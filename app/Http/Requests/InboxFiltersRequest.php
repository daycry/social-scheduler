<?php

namespace App\Http\Requests;

use App\Connectors\Network;
use App\Services\InboxService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Filtros del buzón de comentarios: los mismos en la web y en la API v1. */
class InboxFiltersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(InboxService $inbox): array
    {
        return [
            'network' => ['nullable', Rule::in(array_map(fn (Network $n) => $n->value, $inbox->networks()))],
            'status' => ['nullable', Rule::in(['open', 'closed'])],
            'assigned' => ['nullable', 'string', 'max:36', static function (string $attribute, mixed $value, Closure $fail): void {
                if (! in_array($value, ['me', 'none'], true) && ! Str::isUuid($value)) {
                    $fail('validation.uuid')->translate();
                }
            }],
            'label' => ['nullable', 'string', 'max:'.InboxService::LABEL_MAX],
            'unread' => ['nullable', 'boolean'],
            'hidden' => ['nullable', 'boolean'],
            'has_notes' => ['nullable', 'boolean'],
        ];
    }
}
