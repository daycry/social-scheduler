<?php

namespace App\Services\Studio;

use App\Models\Brand;
use App\Models\Studio\Design;
use App\Models\User;
use App\Services\Studio\Ai\AiProviders;

/**
 * Datos con los que se abre un diseño: la marca (kit, recursos, carpetas, tipografías) y el propio diseño con su rol, sus exportaciones
 * y, para quien no es el dueño, todo reescrito hacia las rutas de ficheros compartidos. Una sola orquestacion para la web (`web`) y la API
 * (`api`): cada una devuelve su contrato, sin que los controladores repitan la logica.
 */
class StudioEditor
{
    public function __construct(
        private readonly StudioService $studio,
        private readonly StudioAssets $assets,
        private readonly StudioExports $exports,
        private readonly StudioCollab $collab,
        private readonly StudioSharedFiles $shared,
        private readonly StudioFonts $fonts,
        private readonly AiProviders $ai,
    ) {}

    public function brandProps(User $user, Brand $brand, ?array $kit = null): array
    {
        return ['brand' => ['id' => $brand->uuid] + $brand->only(['name', 'timezone']),
            'folders' => $this->studio->folders($user, $brand),
            'fonts' => $this->brandFonts($user, $brand, $kit ?? $this->studio->kit($user, $brand))];
    }

    private function brandFonts(User $user, Brand $brand, array $kit): array
    {
        $catalog = $this->fonts->activeCatalog($user, $brand);
        // El kit puede conservar una tipografía archivada, que el catálogo no incluye.
        $archived = $this->fonts->many($user, $brand, array_diff(array_filter($kit['font_ids'] ?? []), array_column($catalog, 'id')))
            ->map(fn ($font) => $this->fonts->present($font))->values()->all();

        return array_merge($catalog, $archived);
    }

    public function identityProps(User $user, Brand $brand): array
    {
        $kit = $this->studio->kit($user, $brand);

        return ['kit' => $kit, 'assets' => $this->assets->available($user, $brand, $kit['logos'] ?? [])
            ->map(fn ($asset) => $this->assets->present($brand, $asset))->values()->all(),
            'fonts' => $this->brandFonts($user, $brand, $kit)];
    }

    /**
     * Propiedades del editor para la web (y su JSON): la marca del dueno mas el diseño, el acceso de quien lo abre y su historial de exportaciones.
     *
     * @return array<string, mixed>
     */
    public function web(User $actor, Design $design, int $exportsPage): array
    {
        $access = $this->collab->access($actor, $design);
        $role = $access['role'];
        $user = $this->collab->authorize($actor, $design, 'view');
        $design = $this->studio->owned($user, $design);
        $brand = Brand::ownedBy($user->id)->findOrFail($design->brand_id);
        $history = $this->exports->paginated($user, $design, $exportsPage);

        $kit = $this->studio->kit($user, $brand);
        $props = $this->brandProps($user, $brand, $kit) + ['kit' => $kit];
        $props['assets'] = $this->assets->presented($user, $brand, $design);
        $presented = $this->studio->present($actor, $design);
        $props['fonts'] = collect(array_merge($props['fonts'], $presented['fonts']))->unique('id')->values()->all();

        if ($role !== 'owner') {
            $routes = ['asset' => fn (string $id) => route('studio.shared.asset', ['design' => $design->uuid, 'media' => $id], false), 'font' => fn (string $id) => route('studio.shared.font', ['design' => $design->uuid, 'font' => $id], false)];
            $rewritten = $this->shared->rewrite($design, $role, $props['assets'], $props['fonts'], $routes);
            $props['assets'] = $rewritten['assets'];
            $presented['fonts'] = $this->shared->rewrite($design, $role, [], $presented['fonts'], $routes)['fonts'];
            $props['fonts'] = $role === 'editor' ? $rewritten['fonts'] : $presented['fonts'];
            $props['folders'] = [];
            // Lectores y comentaristas no necesitan la paleta ni las tipografías del kit para ver el diseño.
            $props['kit'] = ['palette' => $role === 'editor' ? $props['kit']['palette'] : [], 'fonts' => $role === 'editor' ? $props['kit']['fonts'] : [], 'font_ids' => $role === 'editor' ? ($props['kit']['font_ids'] ?? []) : [], 'logos' => [], 'guidelines' => '', 'voice' => '', 'watermark' => StudioWatermark::defaults()];
            $history = null;
        }

        return $props + ['design' => $presented, 'access' => $access, 'ai_configured' => $role === 'owner' && $this->ai->anyConfigured(),
            'exports' => $history ? $this->exports->presentMany($user, $history->getCollection()) : [],
            'exports_pagination' => $history ? $this->exports->pageMetadata($history) : self::emptyPagination()];
    }

    /**
     * Respuesta de `GET designs/{design}` de la API: el diseño presentado con su kit, recursos y exportaciones.
     *
     * @return array<string, mixed>
     */
    public function api(User $actor, Design $design, int $exportsPage): array
    {
        $role = $this->collab->role($actor, $design);
        $owner = $this->collab->authorize($actor, $design, 'view');
        $design = $this->studio->owned($owner, $design);
        $brand = Brand::ownedBy($owner->id)->findOrFail($design->brand_id);
        $history = $this->exports->paginated($owner, $design, $exportsPage);
        $presented = $this->studio->present($actor, $design, true);
        $assets = $this->assets->presented($owner, $brand, $design, true);
        $kit = $this->studio->kit($owner, $brand);
        $exports = $this->exports->presentMany($owner, $history->getCollection());
        $pagination = $this->exports->pageMetadata($history);
        if ($role !== 'owner') {
            $routes = ['asset' => fn (string $id) => route('api.studio.shared.asset', ['design' => $design->uuid, 'media' => $id], false), 'font' => fn (string $id) => route('api.studio.shared.font', ['design' => $design->uuid, 'font' => $id], false)];
            $assets = $this->shared->rewrite($design, $role, $assets, [], $routes, true)['assets'];
            $presented['fonts'] = $this->shared->rewrite($design, $role, [], $presented['fonts'], $routes, true)['fonts'];
            $kit = ['palette' => $role === 'editor' ? $kit['palette'] : [], 'fonts' => $role === 'editor' ? $kit['fonts'] : [], 'logos' => [], 'guidelines' => '', 'voice' => ''];
            $exports = [];
            $pagination = self::emptyPagination();
        }

        return $presented + ['kit' => $kit, 'assets' => $assets, 'exports' => $exports, 'exports_pagination' => $pagination];
    }

    /** @return array{current_page: int, last_page: int, per_page: int, total: int, has_more: bool} */
    private static function emptyPagination(): array
    {
        return ['current_page' => 1, 'last_page' => 1, 'per_page' => 50, 'total' => 0, 'has_more' => false];
    }
}
