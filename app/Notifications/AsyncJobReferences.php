<?php

namespace App\Notifications;

use App\Models\Brand;
use App\Models\Studio\Design;

final class AsyncJobReferences
{
    public static function brandUuid(?int $id): ?string
    {
        return $id === null ? null : Brand::withoutUserScope()->whereKey($id)->value('uuid');
    }

    public static function url(?string $url): ?string
    {
        // Jobs queued before the cutover can carry the relative URL of a Canva job or Studio export.
        if ($url !== null && preg_match('~^/brands/(\d+)/canva$~D', $url, $parts)) {
            $uuid = self::brandUuid((int) $parts[1]);

            return $uuid === null ? null : route('canva.index', $uuid, false);
        }
        if ($url !== null && preg_match('~^/studio/designs/(\d+)/edit$~D', $url, $parts)) {
            $uuid = Design::withoutUserScope()->whereKey((int) $parts[1])->value('uuid');

            return $uuid === null ? null : route('studio.designs.edit', $uuid, false);
        }

        return $url;
    }
}
