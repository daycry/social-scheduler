<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Capa unica para web y MCP: exige siempre el usuario explicito, de modo que
 * ninguna ruta de entrada pueda consultar marcas sin identidad.
 */
class BrandService
{
    public function __construct(private readonly AiDailyQuota $aiQuota) {}

    /** @return Collection<int, Brand> */
    public function list(User $user): Collection
    {
        return Brand::ownedBy($user->id)->orderBy('name')->get();
    }

    public function find(User $user, int|string $id): ?Brand
    {
        return Brand::ownedBy($user->id)->find($id);
    }

    /** @param array{name: string, description?: ?string, timezone?: string} $data */
    public function create(User $user, array $data): Brand
    {
        $brand = new Brand($data);
        $brand->user_id = $user->id;
        $brand->save();

        return $brand;
    }

    /** @param array{name?: string, description?: ?string, timezone?: string} $data */
    public function update(Brand $brand, array $data): Brand
    {
        $brand->update($data);

        return $brand;
    }

    public function delete(Brand $brand): void
    {
        DB::transaction(function () use ($brand): void {
            // Comparte el orden de bloqueo con la admisión de texto e imágenes.
            $user = User::query()->whereKey($brand->user_id)->lockForUpdate()->firstOrFail();
            $at = CarbonImmutable::now('UTC');
            $usage = $this->aiQuota->brandImageUsage($user, $brand, $at);

            if ($brand->delete()) {
                $this->aiQuota->preserveDeletedBrandUsage($user, $at, $usage);
            }
        });
    }
}
