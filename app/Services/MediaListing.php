<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use App\Services\Media\ResourceLibrary;
use App\Services\Media\ResourceUsage;
use App\Services\Studio\StudioAssets;
use App\Support\CursorPage;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Listado de la media de un usuario con el contrato de cursor comun: lo comparten la web, la API v1 y el MCP. */
class MediaListing
{
    public function owned(User $user, string $uuid): MediaAsset
    {
        return MediaAsset::ownedBy($user)->where('uuid', $uuid)->firstOrFail();
    }

    public const STATUSES = [MediaAsset::STATUS_READY, MediaAsset::STATUS_PENDING, MediaAsset::STATUS_INVALID, 'todos'];

    /** Filtro por tipo. Sin él se listan solo los publicables (imagen y video); `pdf` es la biblioteca de documentos de Canva, que no se publica en ninguna red. */
    public const KINDS = [MediaAsset::KIND_IMAGE, MediaAsset::KIND_VIDEO, MediaAsset::KIND_PDF, MediaAsset::KIND_AUDIO];

    /**
     * @return array{media: list<array<string, mixed>>, has_more: bool, next_cursor: ?string}
     *
     * @throws InvalidArgumentException si `status` no es uno de STATUSES o `kind` no es uno de KINDS
     */
    public function page(User $user, ?string $status = null, mixed $limit = null, mixed $cursor = null, bool $web = false, ?string $kind = null, array $filters = []): array
    {
        $status ??= MediaAsset::STATUS_READY;
        if (! in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('status debe ser listo, pendiente, invalido o todos.');
        }

        if ($kind !== null && ! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('kind debe ser image, video, audio o pdf.');
        }

        $brand = isset($filters['brand_id']) ? Brand::ownedBy($user)->where('uuid', $filters['brand_id'])->firstOrFail() : null;
        $scope = $filters['scope'] ?? 'folder';
        if ((! $brand && (isset($filters['scope']) || isset($filters['folder_id']))) || ($scope !== 'folder' && isset($filters['folder_id']))) {
            throw ValidationException::withMessages(['scope' => ['Elige una marca y usa folder para consultar una carpeta.']]);
        }
        $folder = $brand ? app(ResourceLibrary::class)->destination($brand, $filters['folder_id'] ?? null) : null;
        $sort = $filters['sort'] ?? 'recent';
        $kinds = $brand && $scope !== 'picker' ? self::KINDS : [MediaAsset::KIND_IMAGE, MediaAsset::KIND_VIDEO];
        $query = MediaAsset::ownedBy($user)->whereIn('kind', $kind === null ? $kinds : [$kind]);
        if ($scope === 'picker') {
            $query->whereIn('kind', [MediaAsset::KIND_IMAGE, MediaAsset::KIND_VIDEO]);
        }
        if ($brand) {
            $links = StudioAsset::ownedBy($user)->select('media_asset_id');
            if ($scope === 'unclassified') {
                $query->whereNotIn('id', $links);
            } else {
                $links->where('brand_id', $brand->id);
                if ($scope === 'folder') {
                    $links->where('folder_id', $folder?->id);
                }
                if ($scope !== 'picker' || $sort === 'name') {
                    $query->whereIn('id', $links);
                }
            }
        }
        $search = $filters['search'] ?? '';
        if ($search !== '') {
            $query->whereRaw("lower(original_name) LIKE ? ESCAPE '!'", ['%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%']);
        }
        $criteria = [];
        foreach (['date_from' => '>=', 'date_to' => '<'] as $field => $operator) {
            if (isset($filters[$field])) {
                $criteria[$field] = $filters[$field];
                $day = CarbonImmutable::parse($criteria[$field], $brand?->timezone ?: 'UTC')->startOfDay();
                $boundary = ($field === 'date_to' ? $day->addDay() : $day)->utc();
                $query->where('media_assets.created_at', $operator, $boundary);
                $criteria[$field] = $boundary->toIso8601String();
            }
        }
        foreach (['min_size' => '>=', 'max_size' => '<='] as $field => $operator) {
            if (isset($filters[$field])) {
                $criteria[$field] = (int) $filters[$field];
                $query->whereRaw("COALESCE(media_assets.size, media_assets.declared_size) $operator ?", [$criteria[$field]]);
            }
        }
        $usage = app(ResourceUsage::class);
        if (! empty($filters['unused'])) {
            $usage->filterUnused($query, $user->id);
            $criteria['unused'] = true;
        }
        if (($filters['origin'] ?? null) === 'export') {
            $usage->filterExports($query, $user->id);
            $criteria['origin'] = 'export';
        }
        if ($status !== 'todos') {
            $query->where('status', $status);
        }
        if ($sort === 'name') {
            $query->orderBy('original_name')->orderBy('id');
        } elseif ($scope === 'picker') {
            $query->join('studio_assets as picker_link', 'picker_link.media_asset_id', '=', 'media_assets.id')
                ->where('picker_link.brand_id', $brand->id)->where('picker_link.user_id', $user->id)
                ->select('media_assets.*', 'picker_link.id as link_id')->orderByDesc('link_id');
        } else {
            $query->latest('id');
        }
        $binding = json_encode([$user->id, $brand?->uuid, $scope, $folder?->uuid, $sort, $kind, $status, $filters['search'] ?? '', ...$criteria], JSON_THROW_ON_ERROR);
        [$rows, $page] = CursorPage::fetch($query, $limit, $cursor, 'media:'.hash('sha256', $binding));

        $media = $rows->map(function (MediaAsset $asset) use ($web, $brand, $scope) {
            if ($web && $brand && $scope !== 'unclassified') {
                return app(StudioAssets::class)->present($brand, $asset);
            }

            return self::present($asset, $web) + ($web && $brand ? ['resource_thumbnail_url' => $asset->thumbnailUrl()] : []);
        });

        return ['media' => $media->values()->all()] + $page;
    }

    /**
     * Forma de un fichero. Las URLs de vista previa y descarga son de la web (piden la sesion del navegador): no sirven a un cliente de la API
     * ni del MCP, que no las reciben.
     *
     * @return array<string, mixed>
     */
    public static function present(MediaAsset $asset, bool $web = false): array
    {
        return $web ? $asset->toPublicArray() : array_diff_key($asset->toPublicArray(), ['preview_url' => true, 'thumbnail_url' => true, 'download_url' => true]);
    }
}
