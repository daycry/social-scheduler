<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

trait HasPublicUuid
{
    use HasUuids;

    public function initializeHasPublicUuid(): void
    {
        $this->mergeHidden(['uuid']);
    }

    public function uniqueIds(): array
    {
        return ['uuid'];
    }
}
