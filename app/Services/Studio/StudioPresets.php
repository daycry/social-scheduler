<?php

namespace App\Services\Studio;

class StudioPresets
{
    /** @return list<array{key: string, label: string, w: int, h: int, safeZone: array{top: int, bottom: int, left: int, right: int}}> */
    public function all(): array
    {
        return json_decode(file_get_contents(resource_path('js/Studio/format-presets.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
