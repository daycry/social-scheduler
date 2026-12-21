<?php

namespace App\Services\Studio;

use App\Models\Brand;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

class StudioTemplates
{
    private ?array $entries = null;

    public function __construct(private StudioService $studio, private StudioAutomation $automation) {}

    public function all(): array
    {
        return array_values($this->entries());
    }

    public function keys(): array
    {
        return array_keys($this->entries());
    }

    public function document(User $user, Brand $brand, mixed $key): array
    {
        $template = is_string($key) ? ($this->entries()[$key] ?? null) : null;
        if ($template === null) {
            throw ValidationException::withMessages(['template' => 'Claves válidas: '.implode(', ', $this->keys()).'.']);
        }

        $document = $template['document'];
        $kit = $this->studio->systemTemplateKit($user, $brand);
        if ($kit !== []) {
            $document = $this->automation->applyKit($user, $brand, $document, [], $kit)['document'];
        }

        return $this->automation->independent($document);
    }

    private function entries(): array
    {
        return $this->entries ??= array_column(
            File::json(resource_path('js/Studio/templates.generated.json'), flags: JSON_THROW_ON_ERROR),
            null,
            'key',
        );
    }
}
