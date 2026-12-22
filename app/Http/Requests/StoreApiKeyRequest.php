<?php

namespace App\Http\Requests;

use App\Mcp\Abilities;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Alta de una API key: nombre, permisos del catálogo y caducidad con un tope configurable. */
class StoreApiKeyRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', Rule::in(Abilities::keys())],
            'expires_at' => ['nullable', 'date', 'after:now', 'before_or_equal:'.now()->addDays($this->maxDays())->toDateString()],
        ];
    }

    /** La fecha elegida manda; sin fecha, el valor por defecto (nunca 0 ni sin caducidad). */
    public function expiresAt(): Carbon
    {
        $chosen = $this->validated('expires_at');

        return $chosen !== null
            ? Carbon::parse($chosen)->endOfDay()
            : now()->addDays(min($this->maxDays(), max(1, (int) config('services.mcp.key_default_days', 365))));
    }

    private function maxDays(): int
    {
        return max(1, (int) config('services.mcp.key_max_days', 730));
    }
}
