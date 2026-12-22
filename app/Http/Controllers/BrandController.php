<?php

namespace App\Http\Controllers;

use App\Http\Requests\BrandRequest;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\BrandKit;
use App\Services\BrandService;
use App\Services\Studio\StudioEditor;
use App\Services\Studio\StudioWatermark;
use App\Support\PublicId;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class BrandController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly BrandService $brands) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Brand::class);

        return Inertia::render('Brands/Index', [
            'brands' => $this->brands->list($request->user())->map(fn (Brand $b) => [...$b->toArray(), 'avatar_url' => $this->avatarUrl($b)])->values(),
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorize('create', Brand::class);

        return Inertia::render('Brands/Form', ['brand' => null, 'images' => $this->images($request)]);
    }

    public function store(BrandRequest $request): RedirectResponse
    {
        $this->authorize('create', Brand::class);
        $this->brands->create($request->user(), PublicId::resolveFields($request->validated(), MediaAsset::ownedBy($request->user()->id)->where('kind', 'image')->where('status', 'listo'), ['avatar_media_id']));

        return redirect()->route('brands.index');
    }

    public function show(Request $request, Brand $brand, StudioEditor $editor): Response
    {
        $this->authorize('view', $brand);
        $identity = $request->query('tab') === 'identity';

        return Inertia::render('Brands/Show', [
            'brand' => $brand,
            'activeTab' => $identity ? 'identity' : 'overview',
            'identity' => $identity ? $editor->identityProps($request->user(), $brand) + ['maxLogos' => BrandKit::MAX_LOGOS, 'imageUploadMimes' => config('media.allowed_mimes.image'), 'watermarkLimits' => StudioWatermark::logoLimits()] : null,
        ]);
    }

    public function edit(Request $request, Brand $brand): Response
    {
        $this->authorize('update', $brand);

        return Inertia::render('Brands/Form', ['brand' => $brand, 'images' => $this->images($request), 'avatar_url' => $this->avatarUrl($brand)]);
    }

    public function update(BrandRequest $request, Brand $brand): RedirectResponse
    {
        $this->authorize('update', $brand);
        $this->brands->update($brand, PublicId::resolveFields($request->validated(), MediaAsset::ownedBy($request->user()->id)->where('kind', 'image')->where('status', 'listo'), ['avatar_media_id']));

        return redirect()->route('brands.index');
    }

    public function destroy(Brand $brand): RedirectResponse
    {
        $this->authorize('delete', $brand);
        $this->brands->delete($brand);

        return redirect()->route('brands.index')->with('success', "Marca «{$brand->name}» eliminada.");
    }

    /**
     * Avatar de la marca con URL ESTABLE (la que usa el selector del layout): autoriza y redirige a la imagen con una URL temporal
     * de vida mayor que la cache (el `src` no cambia en cada navegacion y el navegador la reutiliza 1 h).
     */
    public function avatar(Brand $brand): RedirectResponse
    {
        $this->authorize('view', $brand);
        $media = $brand->avatar_media_id ? MediaAsset::query()->find($brand->avatar_media_id) : null;
        if (! $media || ! $media->isReady()) {
            abort(404);
        }

        try {
            $url = $media->publicUrl(120);
        } catch (\Throwable) {
            abort(404);
        }

        return redirect()->away($url)->header('Cache-Control', 'private, max-age=3600');
    }

    /** Imagenes listas del usuario que puede elegir como avatar. */
    private function images(Request $request): array
    {
        return MediaAsset::query()->where('kind', MediaAsset::KIND_IMAGE)->where('status', MediaAsset::STATUS_READY)
            ->latest()->limit(50)->get()->map(fn (MediaAsset $m) => $m->toPublicArray())->values()->all();
    }

    /** URL temporal del avatar; si el disco no puede firmarla, la marca simplemente no muestra imagen. */
    private function avatarUrl(Brand $brand): ?string
    {
        if (! $brand->avatar_media_id) {
            return null;
        }

        try {
            return MediaAsset::query()->find($brand->avatar_media_id)?->publicUrl(60);
        } catch (\Throwable) {
            return null;
        }
    }
}
