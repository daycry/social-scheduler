<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Studio\StudioThumbnails;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StudioThumbnailController extends Controller
{
    /** La firma temporal da acceso a la miniatura de un diseno; no se reenvia ninguna cookie. */
    public function __invoke(StudioThumbnails $thumbnails, string $design, string $owner): StreamedResponse
    {
        $ownerId = User::query()->where('uuid', $owner)->firstOrFail()->id;
        $path = DB::table('studio_designs')->where('uuid', $design)->where('user_id', $ownerId)->value('thumbnail_path');
        abort_unless(is_string($path) && str_starts_with($path, StudioThumbnails::ROOT.'/'.$ownerId.'/') && ! str_contains($path, '..'), 404);
        if (! Storage::disk('local')->exists($path)) {
            $thumbnails->forgetMissing($design, $path);
            abort(404);
        }

        return Storage::disk('local')->response($path, null, [
            'Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "sandbox; default-src 'none'",
        ]);
    }
}
