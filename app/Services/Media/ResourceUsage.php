<?php

namespace App\Services\Media;

use App\Enums\Audience;
use App\Enums\PostStatus;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use App\Services\Studio\StudioAssets;
use App\Support\Ownership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ResourceUsage
{
    /** Usos que impiden quitar el archivo de su marca y borrarlo. Los demás solo informan. */
    private const REASONS = [
        'post' => 'El archivo se usa en una publicación; quítalo de ella antes de borrarlo.',
        'trash' => 'El archivo se usa en una publicación de la papelera; elimínala definitivamente o espera a que caduque.',
        'design' => 'Un diseño vigente usa el archivo.',
        'kit' => 'El kit de la marca usa el archivo.',
        'series' => 'El archivo se usa en una serie recurrente activa; quítalo de ella o cancela la serie antes de borrarlo.',
        'autolist' => 'El archivo se usa en una autolista; quítalo de su cola antes de borrarlo.',
        'template' => 'El archivo se usa en una plantilla de publicación; quítalo de ella antes de borrarlo.',
        'smartlink' => 'El archivo se usa en el SmartLink de la marca; quítalo de allí antes de borrarlo.',
        'site' => 'El archivo se usa en un sitio web de la marca; quítalo de sus páginas antes de borrarlo.',
        'avatar' => 'El archivo es la imagen de la marca; cámbiala en Editar marca antes de borrarlo.',
        'watermark' => 'Una exportación pendiente usa el logotipo.',
        'export' => 'El archivo se usa en una exportación reciente del Estudio y está protegido durante %d días desde que se generó.',
    ];

    /** Tipos de uso que son una publicación. */
    private const POSTS = ['post', 'published', 'trash'];

    /** Todas las ramas se correlacionan con el archivo y verifican el propietario de la marca. */
    private function base(string $table, int $ownerId): Query
    {
        return DB::table($table.' as src')->join('brands as b', 'b.id', '=', 'src.brand_id')->where('b.user_id', $ownerId)
            ->whereColumn('src.user_id', 'b.user_id')->select('b.uuid as brand_id', 'b.name as brand');
    }

    /** @return array<string, Query> Contenido vivo que dejaría de funcionar sin el archivo. */
    private function blockingSources(int $ownerId, Audience $audience = Audience::Web): array
    {
        $published = PostStatus::Published->value;
        $post = $this->base('posts', $ownerId)->selectRaw("case when src.deleted_at is null then 'post' else 'trash' end as type, src.uuid as id, substr(src.text, 1, 120) as name");

        return [
            'post' => (clone $post)->whereNotIn('src.id', $this->publishedPosts($ownerId, $audience))
                ->join('post_media as pm', 'pm.post_id', '=', 'src.id')->whereColumn('pm.media_asset_id', 'media_assets.id'),
            'post_target' => $this->joinTargetMedia($post, $audience)->where('t.status', '!=', $published),
            'design' => $this->base('studio_designs', $ownerId)->selectRaw("'design' as type, src.uuid as id, substr(src.name, 1, 120) as name")->whereNull('src.deleted_at')
                ->join('studio_design_resources as dr', 'dr.design_id', '=', 'src.id')->whereColumn('dr.media_asset_id', 'media_assets.id'),
            'kit' => $this->base('studio_brand_kits', $ownerId)->selectRaw("'kit' as type, b.uuid as id, substr(b.name, 1, 120) as name")
                ->where(fn ($q) => $q->whereColumn('src.watermark->logo_id', 'media_assets.uuid')->orWhereRaw($this->containsUuid('src.logos'))),
            'series' => $this->base('post_series', $ownerId)->selectRaw("'series' as type, src.uuid as id, substr(src.frequency, 1, 120) as name")
                ->join('post_series_media as sm', 'sm.post_series_id', '=', 'src.id')->whereColumn('sm.media_asset_id', 'media_assets.id'),
            'autolist' => $this->base('autolists', $ownerId)->selectRaw("'autolist' as type, src.uuid as id, substr(src.name, 1, 120) as name")
                ->join('autolist_items as ai', 'ai.autolist_id', '=', 'src.id')->whereColumn('ai.user_id', 'b.user_id')
                ->join('autolist_item_media as am', 'am.autolist_item_id', '=', 'ai.id')->whereColumn('am.media_asset_id', 'media_assets.id'),
            'template' => $this->base('post_templates', $ownerId)->selectRaw("'template' as type, src.uuid as id, substr(src.name, 1, 120) as name")
                ->join('post_template_media as pt', 'pt.post_template_id', '=', 'src.id')->whereColumn('pt.media_asset_id', 'media_assets.id'),
            'smartlink' => $this->base('smart_links', $ownerId)->selectRaw("'smartlink' as type, b.uuid as id, substr(src.title, 1, 120) as name")
                ->where(fn ($q) => $q->whereColumn('src.avatar_media_id', 'media_assets.id')
                    ->orWhereExists(DB::table('smart_link_blocks as sb')->whereColumn('sb.smart_link_id', 'src.id')->whereColumn('sb.media_id', 'media_assets.id'))),
            'site' => $this->base('sites', $ownerId)->selectRaw("'site' as type, src.uuid as id, substr(src.title, 1, 120) as name")
                ->where(fn ($q) => $q->whereRaw('instr(src.draft, media_assets.uuid) > 0')
                    ->orWhere(fn ($live) => $live->where('src.is_published', true)->whereRaw('instr(src.published, media_assets.uuid) > 0'))),
            'avatar' => DB::table('brands as b')->where('b.user_id', $ownerId)->whereColumn('b.avatar_media_id', 'media_assets.id')
                ->selectRaw("b.uuid as brand_id, b.name as brand, 'avatar' as type, b.uuid as id, substr(b.name, 1, 120) as name"),
        ];
    }

    /** @return list<Query> Historial: se muestra y cuenta como uso, pero no protege el archivo por sí solo. */
    private function informativeSources(int $ownerId, Audience $audience = Audience::Web): array
    {
        $published = PostStatus::Published->value;
        $post = $this->base('posts', $ownerId)->selectRaw("'published' as type, src.uuid as id, substr(src.text, 1, 120) as name");
        $sources = [
            (clone $post)->whereIn('src.id', $this->publishedPosts($ownerId, $audience))
                ->join('post_media as pm', 'pm.post_id', '=', 'src.id')->whereColumn('pm.media_asset_id', 'media_assets.id'),
            $this->joinTargetMedia($post, $audience)->where('t.status', $published),
            $this->base('studio_designs', $ownerId)->selectRaw("'history' as type, src.uuid as id, substr(src.name, 1, 120) as name")
                ->join('studio_design_revisions as r', 'r.design_id', '=', 'src.id')->whereColumn('r.user_id', 'b.user_id')
                ->join('studio_revision_resources as rr', 'rr.revision_id', '=', 'r.id')->whereColumn('rr.media_asset_id', 'media_assets.id')
                ->where(fn ($q) => $q->whereNotNull('src.deleted_at')->orWhereNotExists(DB::table('studio_design_resources as current_use')
                    ->whereColumn('current_use.design_id', 'src.id')->whereColumn('current_use.media_asset_id', 'media_assets.id'))),
        ];

        return $this->exportGuardDays() > 0 ? [...$sources, $this->recentExports($ownerId)] : $sources;
    }

    /** Publicaciones que quien pregunta ve como publicadas: el estado de una mixta depende de los destinos que ve. */
    private function publishedPosts(int $ownerId, Audience $audience): Builder
    {
        return Post::withTrashed()->ownedBy($ownerId)->withStatusFor(PostStatus::Published, $audience)->select('id');
    }

    private function joinTargetMedia(Query $post, Audience $audience): Query
    {
        return (clone $post)->join('post_targets as t', 't.post_id', '=', 'src.id')->whereColumn('t.user_id', 'b.user_id')
            ->whereNotIn('t.network', $audience->hiddenNetworks())
            ->join('post_target_media as tm', 'tm.post_target_id', '=', 't.id')
            ->where(fn ($q) => $q->whereColumn('tm.media_asset_id', 'media_assets.id')->orWhereColumn('tm.cover_id', 'media_assets.id'));
    }

    private function exportGuardDays(): int
    {
        return (int) config('studio.export_media_guard_days', 30);
    }

    private function recentExports(int $ownerId): Query
    {
        return $this->base('studio_design_exports', $ownerId)->selectRaw("'export' as type, src.uuid as id, src.format as name")
            ->join('studio_export_resources as er', 'er.export_id', '=', 'src.id')->whereColumn('er.media_asset_id', 'media_assets.id')
            ->where('src.status', 'ready')->where('src.created_at', '>=', now()->subDays($this->exportGuardDays()));
    }

    /**
     * Motivo por el que el archivo no se puede borrar (`null` = libre). Los diseños y el kit tienen comprobación propia:
     * `DesignResourceIndex::protectedAssets` y `MediaAsset::usageReason`.
     */
    public function deletionReason(MediaAsset $asset): ?string
    {
        $sources = array_diff_key($this->blockingSources($asset->user_id), ['design' => true, 'kit' => true]);
        if ($this->exportGuardDays() > 0) {
            $sources[] = $this->recentExports($asset->user_id);
        }

        return $this->firstReason($sources, $asset);
    }

    /** @param  array<Query>  $sources */
    private function firstReason(array $sources, MediaAsset $asset, ?Brand $brand = null): ?string
    {
        foreach ($sources as $source) {
            $use = $this->forAsset($source, $asset)->when($brand, fn ($q) => $q->where('b.id', $brand->id))->first();
            if ($use !== null) {
                return sprintf(self::REASONS[$use->type], $this->exportGuardDays());
            }
        }

        return null;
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
        foreach ([...array_values($this->blockingSources($ownerId)), ...$this->informativeSources($ownerId)] as $source) {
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

    /** Motivo por el que el archivo no se puede quitar de Recursos de esta marca. */
    public function localReason(Brand $brand, MediaAsset $asset): ?string
    {
        return $this->firstReason([...array_values($this->blockingSources($brand->user_id)), $this->watermarkUse($brand->user_id)], $asset, $brand);
    }

    private function forAsset(Query $query, MediaAsset $asset): Query
    {
        return $query->crossJoin('media_assets')->where('media_assets.id', $asset->id);
    }

    /**
     * Usos del archivo. Para los clientes externos, sin las publicaciones ni los destinos de las redes que solo se gestionan desde la web: si
     * los hay, `web_only_networks` lo avisa, porque también impiden borrarlo.
     */
    public function detail(User $user, Brand $brand, string $uuid, string $scope = 'folder', Audience $audience = Audience::Web): array
    {
        Ownership::assert($brand, $user);
        $uuid = strtolower($uuid);
        $asset = $scope === 'unclassified'
            ? app(ResourceLibrary::class)->unclassified($user, $uuid)
            : app(StudioAssets::class)->ownedByUuid($user, $brand, $uuid);
        $query = $this->uses($user, $brand, $asset, Audience::Web);
        $hidden = $audience->hiddenNetworks();
        $webOnly = $hidden === [] ? collect() : PostTarget::ownedBy($user->id)->whereIn('network', $hidden)
            ->whereIn('post_id', Post::withTrashed()->ownedBy($user)->whereIn('uuid', (clone $query)->whereIn('type', self::POSTS)->select('id'))->select('id'))
            ->distinct()->pluck('network');
        if ($webOnly->isNotEmpty()) {
            $query = $this->uses($user, $brand, $asset, $audience)->where(fn ($q) => $q->whereNotIn('type', self::POSTS)
                ->orWhereIn('id', Post::withTrashed()->ownedBy($user)->visibleTo($audience)->select('uuid')));
        }

        $visible = (clone $query)->orderBy('type')->orderBy('id')->limit(50)->get();

        return ['uses' => $this->withPostState($visible, $user, $audience)->all(), 'total' => $query->count()]
            + ($webOnly->isEmpty() ? [] : ['web_only_networks' => $audience->hiddenAmong($webOnly)]);
    }

    private function uses(User $user, Brand $brand, MediaAsset $asset, Audience $audience): Query
    {
        $uses = DB::table('studio_assets as a')->join('brands as b', 'b.id', '=', 'a.brand_id')
            ->where('a.user_id', $user->id)->where('b.user_id', $user->id)->where('a.media_asset_id', $asset->id)->where('b.id', '!=', $brand->id)
            ->selectRaw("b.uuid as brand_id, b.name as brand, 'brand' as type, b.uuid as id, substr(b.name, 1, 120) as name");
        foreach ([...array_values($this->blockingSources($user->id, $audience)), ...$this->informativeSources($user->id, $audience), $this->watermarkUse($user->id)] as $source) {
            $uses->union($this->forAsset($source, $asset));
        }

        return DB::query()->fromSub($uses, 'visible_uses');
    }

    /** Estado y fecha de las publicaciones, para distinguir en la lista las que comparten texto o no lo tienen. */
    private function withPostState(Collection $uses, User $user, Audience $audience): Collection
    {
        $posts = Post::withTrashed()->ownedBy($user)->whereIn('uuid', $uses->whereIn('type', self::POSTS)->pluck('id'))->with('targets:id,post_id,network,status')
            ->get(['id', 'uuid', 'status', 'scheduled_at'])->keyBy('uuid');

        return $uses->map(function (object $use) use ($posts, $audience) {
            $post = $posts->get($use->id);
            $use->status = $post?->statusFor($audience)->value;
            $use->date = $post?->scheduled_at?->toIso8601String();

            return $use;
        });
    }

    /** Página de la aplicación donde se ve o se cambia cada uso. */
    public static function url(object $use): ?string
    {
        return match ($use->type) {
            'post', 'published' => route('posts.edit', $use->id, false),
            'trash' => route('trash.index', absolute: false),
            'design' => route('studio.designs.edit', $use->id, false),
            'template' => route('brands.posts.create', $use->brand_id, false),
            'kit' => route('brands.show', ['brand' => $use->brand_id, 'tab' => 'identity'], false),
            'avatar' => route('brands.edit', $use->brand_id, false),
            'series' => route('series.index', absolute: false),
            'autolist' => route('autolists.index', absolute: false),
            'smartlink' => route('smartlinks.index', ['brand' => $use->brand_id], false),
            'site' => route('sites.edit', $use->id, false),
            'brand' => route('brands.resources.index', $use->brand_id, false),
            default => null,
        };
    }
}
