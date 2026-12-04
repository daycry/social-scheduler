<?php

namespace App\Support;

use App\Models\Brand;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Marca seleccionada en el shell. Prioridad: `?brand_id=` de la query (si es del usuario; se persiste en la
 * sesion) > marca guardada en la sesion > primera marca por nombre. Una marca ajena en la query se ignora aqui
 * (los controladores que la exigen responden 404 por su cuenta).
 */
class CurrentBrand
{
    public const SESSION_KEY = 'current_brand_id';

    /** Marcas del usuario (el UserScope ya limita) — una sola consulta por peticion. */
    public static function brands(Request $request): Collection
    {
        if (! $request->attributes->has('shell.brands')) {
            $request->attributes->set('shell.brands', Brand::query()->orderBy('name')->get());
        }

        return $request->attributes->get('shell.brands');
    }

    /** La marca de un diseño propio prevalece sobre la query del enlace que lo abre. */
    public static function align(Request $request, int $brandId): void
    {
        $brand = self::brands($request)->firstWhere('id', $brandId);
        if ($brand === null) {
            return;
        }

        $request->attributes->set('shell.selected_brand', $brand);
        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $brand->id);
        }
    }

    /** Marca elegida explícitamente, sin caer en la primera. */
    public static function explicit(Request $request): ?Brand
    {
        if (($selected = $request->attributes->get('shell.selected_brand')) instanceof Brand) {
            return $selected;
        }

        $brands = self::brands($request);
        $query = $request->validate(['brand_id' => ['nullable', PublicId::FORMAT]])['brand_id'] ?? null;
        $routeBrand = $request->route('brand');
        if ($routeBrand instanceof Brand && $brands->contains('id', $routeBrand->id)) {
            if ($request->hasSession()) {
                $request->session()->put(self::SESSION_KEY, $routeBrand->id);
            }

            return $routeBrand;
        }

        if (is_string($query) && ($found = $brands->firstWhere('uuid', $query))) {
            if ($request->hasSession()) {
                $request->session()->put(self::SESSION_KEY, $found->id);
            }

            return $found;
        }

        if ($request->hasSession() && ($id = $request->session()->get(self::SESSION_KEY))) {
            return $brands->firstWhere('id', (int) $id);
        }

        return null;
    }

    public static function resolve(Request $request): ?Brand
    {
        return self::explicit($request) ?? self::brands($request)->first();
    }
}
