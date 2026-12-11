<?php

namespace App\Services\Media;

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use App\Services\Studio\StudioAssets;
use App\Support\Ownership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Facades\DB;

final class ResourceUsage
{
    /** Todas las ramas se correlacionan con el archivo y verifican el propietario de la marca. */
    private function sources(int $ownerId, bool $includeInformative = true): array
    {
        $base = fn (string $table) => DB::table($table.' as src')
            ->join('brands as b', 'b.id', '=', 'src.brand_id')->where('b.user_id', $ownerId)
            ->whereColumn('src.user_id', 'b.user_id')->select('b.uuid as brand_id', 'b.name as brand');
        $post = $base('posts')->selectRaw("'post' as type, src.uuid as id, substr(src.text, 1, 120) as name");

        $sources = [
            (clone $post)->join('post_media as pm', 'pm.post_id', '=', 'src.id')->whereColumn('pm.media_asset_id', 'media_assets.id'),
            (clone $post)->join('post_targets as t', 't.post_id', '=', 'src.id')->whereColumn('t.user_id', 'b.user_id')
                ->join('post_target_media as tm', 'tm.post_target_id', '=', 't.id')
                ->where(fn ($q) => $q->whereColumn('tm.media_asset_id', 'media_assets.id')->orWhereColumn('tm.cover_id', 'media_assets.id')),
            $base('studio_designs')->selectRaw("'design' as type, src.uuid as id, substr(src.name, 1, 120) as name")->whereNull('src.deleted_at')
                ->join('studio_design_resources as dr', 'dr.design_id', '=', 'src.id')->whereColumn('dr.media_asset_id', 'media_assets.id'),
            $base('studio_brand_kits')->selectRaw("'kit' as type, b.uuid as id, substr(b.name, 1, 120) as name")
                ->where(fn ($q) => $q->whereColumn('src.watermark->logo_id', 'media_assets.uuid')->orWhereRaw($this->containsUuid('src.logos'))),
            $base('post_series')->selectRaw("'series' as type, src.uuid as id")->selectRaw('substr(src.frequency, 1, 120) as name')
                ->join('post_series_media as sm', 'sm.post_series_id', '=', 'src.id')->whereColumn('sm.media_asset_id', 'media_assets.id'),
            $base('autolists')->selectRaw("'autolist' as type, src.uuid as id, substr(src.name, 1, 120) as name")
                ->join('autolist_items as ai', 'ai.autolist_id', '=', 'src.id')->whereColumn('ai.user_id', 'b.user_id')
                ->join('autolist_item_media as am', 'am.autolist_item_id', '=', 'ai.id')->whereColumn('am.media_asset_id', 'media_assets.id'),
        ];
        if ($includeInformative) {
            $sources[] = $base('studio_designs')->selectRaw("'history' as type, src.uuid as id, substr(src.name, 1, 120) as name")
                ->join('studio_design_revisions as r', 'r.design_id', '=', 'src.id')->whereColumn('r.user_id', 'b.user_id')
                ->join('studio_revision_resources as rr', 'rr.revision_id', '=', 'r.id')->whereColumn('rr.media_asset_id', 'media_assets.id')
                ->where(fn ($q) => $q->whereNotNull('src.deleted_at')->orWhereNotExists(DB::table('studio_design_resources as current_use')
                    ->whereColumn('current_use.design_id', 'src.id')->whereColumn('current_use.media_asset_id', 'media_assets.id')));
            $days = (int) config('studio.export_media_guard_days', 30);
            if ($days > 0) {
                $sources[] = $base('studio_design_exports')->selectRaw("'export' as type, src.uuid as id, src.format as name")
                    ->join('studio_export_resources as er', 'er.export_id', '=', 'src.id')->whereColumn('er.media_asset_id', 'media_assets.id')
                    ->where('src.status', 'ready')->where('src.created_at', '>=', now()->subDays($days));
            }
        }

        return $sources;
    }

    private function containsUuid(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "exists (select 1 from json_each($column) where value = media_assets.uuid)"
            : "JSON_CONTAINS($column, JSON_QUOTE(media_assets.uuid))";
    }

    public function filterExports(Builder $media, int $ownerId): void
    {
        $media->whereExists(DB::table('studio_export_resources as er')->join('studio_design_exports as ex', 'ex.id', '=', 'er.export_id')
            ->whereColumn('er.media_asset_id', 'media_assets.id')->where('ex.user_id', $ownerId)->where('ex.status', 'ready'));
    }

    public function filterUnused(Builder $media, int $ownerId): void
    {
        $media->whereNotIn('media_assets.uuid', $this->watermarkExports($ownerId)
            ->whereNotNull('src.options->watermark->logo_id')->select('src.options->watermark->logo_id'));
        foreach ($this->sources($ownerId) as $source) {
            $media->whereNotExists($source);
        }
    }

    private function watermarkExports(int $ownerId): Query
    {
        return DB::table('studio_design_exports as src')->join('brands as b', 'b.id', '=', 'src.brand_id')
            ->where('b.user_id', $ownerId)->whereColumn('src.user_id', 'b.user_id')->whereIn('src.status', ['pending', 'processing', 'failed']);
    }

    private function watermarkUse(int $ownerId): Query
    {
        return $this->watermarkExports($ownerId)->select('b.uuid as brand_id', 'b.name as brand')
            ->selectRaw("'watermark' as type, src.uuid as id, src.format as name")
            ->whereColumn('src.options->watermark->logo_id', 'media_assets.uuid');
    }

    public function localReason(Brand $brand, MediaAsset $asset): ?string
    {
        foreach ([...$this->sources($brand->user_id, includeInformative: false), $this->watermarkUse($brand->user_id)] as $source) {
            $use = $this->forAsset($source, $asset)->where('b.id', $brand->id)->first();
            if ($use) {
                return match ($use->type) {
                    'design' => 'Un diseño vigente de esta marca usa el archivo.',
                    'post' => 'Una publicación de esta marca usa el archivo.',
                    'series' => 'Una serie de esta marca usa el archivo.',
                    'autolist' => 'Una autolista de esta marca usa el archivo.',
                    'watermark' => 'Una exportación pendiente de esta marca usa el logotipo.',
                    'kit' => 'El kit de esta marca usa el archivo.',
                };
            }
        }

        return null;
    }

    private function forAsset(Query $query, MediaAsset $asset): Query
    {
        return $query->crossJoin('media_assets')->where('media_assets.id', $asset->id);
    }

    public function detail(User $user, Brand $brand, string $uuid, string $scope = 'folder'): array
    {
        Ownership::assert($brand, $user);
        $uuid = strtolower($uuid);
        $asset = $scope === 'unclassified'
            ? MediaAsset::ownedBy($user)->where('uuid', $uuid)->where('status', MediaAsset::STATUS_READY)
                ->whereNotIn('id', StudioAsset::ownedBy($user)->select('media_asset_id'))->firstOrFail()
            : app(StudioAssets::class)->ownedByUuid($user, $brand, $uuid);
        $uses = DB::table('studio_assets as a')->join('brands as b', 'b.id', '=', 'a.brand_id')
            ->where('a.user_id', $user->id)->where('b.user_id', $user->id)->where('a.media_asset_id', $asset->id)->where('b.id', '!=', $brand->id)
            ->selectRaw("b.uuid as brand_id, b.name as brand, 'brand' as type, b.uuid as id, substr(b.name, 1, 120) as name");
        foreach ([...$this->sources($user->id), $this->watermarkUse($user->id)] as $source) {
            $uses->union($this->forAsset($source, $asset));
        }
        $query = DB::query()->fromSub($uses, 'visible_uses');

        return ['uses' => (clone $query)->orderBy('type')->orderBy('id')->limit(50)->get()->all(), 'total' => $query->count()];
    }
}
