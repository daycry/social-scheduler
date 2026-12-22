<?php

namespace App\Services\Studio;

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\Design;
use App\Models\User;
use App\Services\Media\ResourceLibrary;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Recursos del propietario que un colaborador o un enlace necesitan para ver el diseño. Un lector, un comentarista o un
 * enlace solo acceden a lo que el documento referencia; un editor, a toda la biblioteca de la marca del diseño.
 */
class StudioSharedFiles
{
    public function __construct(private readonly StudioAssets $assets, private readonly StudioFonts $fonts) {}

    public function page(User $actor, Design $design, array $filters, bool $api = false): array
    {
        $owner = app(StudioCollab::class)->authorize($actor, $design, 'edit');
        $brand = $this->brand($owner, $design);
        $guest = ! $actor->is($owner);
        if ($guest) {
            unset($filters['unused'], $filters['origin'], $filters['folder_id']);
        }
        $page = $this->assets->page($owner, $brand, $filters, false, allFolders: $guest);
        $page['media'] = $page['assets'];
        unset($page['assets']);
        foreach ($page['media'] as &$asset) {
            unset($asset['thumbnail_url'], $asset['download_url']);
            if ($api) {
                $asset['file_url'] = route('api.studio.shared.asset', [$design, $asset['id']], false);
                unset($asset['preview_url'], $asset['resource_thumbnail_url']);
            } else {
                $asset['preview_url'] = route('studio.shared.asset', [$design, $asset['id']], false);
                $asset['resource_thumbnail_url'] = $asset['resource_thumbnail_url'] ? route('studio.shared.thumbnail', [$design, $asset['id']], false) : null;
            }
        }
        if (! $guest && empty($filters['cursor'])) {
            $page['folders'] = app(ResourceLibrary::class)->folders($brand);
        }

        return $page;
    }

    public function editorAsset(User $actor, Design $design, string $uuid): MediaAsset
    {
        $owner = app(StudioCollab::class)->authorize($actor, $design, 'edit');

        return $this->assets->ownedByUuid($owner, $this->brand($owner, $design), $uuid);
    }

    public function asset(User $owner, Design $design, string $role, string $media, Request $request): StreamedResponse
    {
        abort_unless(in_array($role, ['owner', 'editor'], true) || in_array($media, StudioCollab::assetIds($design->document), true), 404);

        return $this->assets->file($owner, $this->brand($owner, $design), $media, $request);
    }

    public function font(User $owner, Design $design, string $role, string $font, Request $request): StreamedResponse
    {
        $brand = $this->brand($owner, $design);
        abort_unless($role === 'editor' || in_array($font, $this->fonts->resolvedIdsFromDocument($owner->id, $brand->id, $design->document), true), 404);

        return $this->fonts->file($owner, $brand, $font, $request);
    }

    /**
     * Sustituye las URLs privadas de la marca por las del propio diseño compartido.
     *
     * @param  array<int, array<string, mixed>>  $assets
     * @param  array<int, array<string, mixed>>  $fonts
     * @param  array{asset: callable(string): string, font: callable(string): string}  $routes
     * @return array{assets: array<int, array<string, mixed>>, fonts: array<int, array<string, mixed>>}
     */
    public function rewrite(Design $design, string $role, array $assets, array $fonts, array $routes, bool $api = false): array
    {
        $referenced = StudioCollab::assetIds($design->document);
        $assets = collect($assets)->filter(fn (array $asset) => $role === 'editor' || in_array($asset['id'], $referenced, true))
            ->map(fn (array $asset) => ! empty($asset['unavailable']) ? $asset : array_replace($asset, ['preview_url' => $routes['asset']($asset['id'])] + ($api ? ['file_url' => $routes['asset']($asset['id'])] : [])))->values()->all();
        $fonts = collect($fonts)->map(fn (array $font) => array_replace($font, ['file_url' => $routes['font']($font['id'])]))->values()->all();

        return ['assets' => $assets, 'fonts' => $fonts];
    }

    public function brand(User $owner, Design $design): Brand
    {
        return Brand::ownedBy($owner->id)->findOrFail($design->brand_id);
    }
}
