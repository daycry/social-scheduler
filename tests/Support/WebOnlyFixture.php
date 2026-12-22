<?php

namespace Tests\Support;

use App\Analytics\Metric;
use App\Connectors\Network;
use App\Enums\ContentType;
use App\Enums\PostStatus;
use App\Models\AccountSnapshot;
use App\Models\Autolist;
use App\Models\Brand;
use App\Models\CalendarView;
use App\Models\Campaign;
use App\Models\Competitor;
use App\Models\CompetitorSnapshot;
use App\Models\ComposerPreset;
use App\Models\InboxComment;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostMetricSnapshot;
use App\Models\PostSeries;
use App\Models\PostTarget;
use App\Models\Report;
use App\Models\SocialAccount;
use App\Models\Studio\DesignExport;
use App\Models\User;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioService;
use Illuminate\Database\Eloquent\Model;

/**
 * Una marca con Instagram y YouTube. Todo lo que viene de YouTube lleva `SENTINEL` o una de las cifras de `FIGURES`, que no aparecen en
 * ningún otro dato: si salen en una respuesta, YouTube se ha escapado de la web. «Ahora» debe ser el 2026-12-10.
 */
final class WebOnlyFixture
{
    public const SENTINEL = 'YTCENTINELA';

    /** Vistas y seguidores de YouTube por día, y su total de la semana (7 días). */
    public const FIGURES = ['7311731', '8422842', '51182117', '7311741', '51182187'];

    public const MESSAGE = 'YouTube solo está disponible en la web de Social Scheduler.';

    public readonly User $user;

    public readonly Brand $brand;

    public readonly SocialAccount $ig;

    public readonly SocialAccount $yt;

    public readonly MediaAsset $video;

    public readonly Campaign $campaign;

    /** Publicada en Instagram y fallida en YouTube. */
    public readonly Post $mixed;

    /** Borrador con los dos destinos, pendiente de aprobar. */
    public readonly Post $draft;

    /** Programada con los dos destinos; el de Instagram es manual. */
    public readonly Post $scheduled;

    public readonly Post $only;

    /** Publicada solo en YouTube, con etiqueta, enlace y métricas propias. */
    public readonly Post $published;

    public readonly Post $own;

    public readonly Post $mixedTrashed;

    public readonly Post $onlyTrashed;

    public readonly PostSeries $mixedSeries;

    public readonly PostSeries $onlySeries;

    public readonly Autolist $mixedAutolist;

    public readonly Autolist $onlyAutolist;

    public readonly InboxComment $igComment;

    public readonly InboxComment $ytComment;

    public readonly Competitor $ytCompetitor;

    public readonly Report $report;

    public readonly CalendarView $view;

    public readonly DesignExport $export;

    public function __construct()
    {
        $this->user = User::factory()->create();
        $this->brand = Brand::factory()->for($this->user)->create(['name' => 'Marca mixta', 'timezone' => 'UTC']);
        $this->ig = $this->account(Network::Instagram, 'Instagram propio');
        $this->yt = $this->account(Network::YouTube, self::SENTINEL.' canal');
        $this->video = MediaAsset::factory()->video(duration: 45)->for($this->user)->create();
        $this->campaign = Campaign::factory()->for($this->brand)->create(['name' => 'Otoño']);
        $this->posts();
        $this->queues();
        $this->community();
        $this->metrics();
        $this->report = Report::factory()->create(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'from' => '2026-12-01', 'to' => '2026-12-07']);
        $this->report->forceFill(['status' => Report::STATUS_READY, 'path' => 'reports/web.csv', 'size' => 10, 'source_account_ids' => [$this->ig->id, $this->yt->id]])->save();
        $this->view = CalendarView::factory()->create(['user_id' => $this->user->id, 'name' => 'Vista '.self::SENTINEL, 'filters' => ['view' => 'list', 'network' => 'youtube']]);
        $this->save(new ComposerPreset, ['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'network' => 'youtube', 'options' => ['privacy' => self::SENTINEL]]);
        $this->save(new ComposerPreset, ['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'network' => 'tiktok', 'options' => ['disable_comment' => true]]);
        $design = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Pieza', 'document' => StudioDocument::blank()]);
        $this->export = DesignExport::create(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'design_id' => $design->id, 'revision' => 1,
            'format' => 'mp4', 'pages' => ['p1'], 'media_ids' => [$this->video->uuid], 'status' => 'ready']);
    }

    public function key(array $abilities = ['*']): string
    {
        return $this->user->createToken('externo', $abilities)->plainTextToken;
    }

    public function target(Post $post, Network $network): PostTarget
    {
        return PostTarget::withoutUserScope()->where('post_id', $post->id)->where('network', $network)->sole();
    }

    /** Destino tal como lo pide un cliente. */
    public function targetInput(Network $network): array
    {
        return $network === Network::YouTube
            ? ['account_id' => $this->yt->uuid, 'content_type' => ContentType::YouTubeVideo->value]
            : ['account_id' => $this->ig->uuid, 'content_type' => ContentType::InstagramReel->value];
    }

    /** @param  list<Network>  $networks */
    private function post(array $attributes, array $networks, PostStatus $status): Post
    {
        $post = Post::factory()->for($this->user)->create(['brand_id' => $this->brand->id, 'campaign_id' => $this->campaign->id, 'status' => $status,
            'scheduled_at' => '2026-12-15 10:00:00'] + $attributes);
        $post->media()->attach($this->video->id, ['position' => 0]);
        foreach ($networks as $network) {
            $youtube = $network === Network::YouTube;
            PostTarget::factory()->create(['post_id' => $post->id, 'social_account_id' => $youtube ? $this->yt->id : $this->ig->id, 'network' => $network,
                'content_type' => $youtube ? ContentType::YouTubeVideo : ContentType::InstagramReel, 'status' => $status,
                'text' => $youtube ? self::SENTINEL.' texto del destino' : null]);
        }

        return $post;
    }

    /**
     * @template T of Model
     *
     * @param  T  $model
     * @return T
     */
    private function save(Model $model, array $attributes): Model
    {
        $model->forceFill($attributes)->save();

        return $model;
    }

    private function account(Network $network, string $name): SocialAccount
    {
        return SocialAccount::factory()->for($this->user)->create(['brand_id' => $this->brand->id, 'network' => $network, 'name' => $name,
            'username' => str_replace(' ', '_', $name)]);
    }

    private function posts(): void
    {
        $both = [Network::Instagram, Network::YouTube];
        $this->own = $this->post(['text' => 'Solo Instagram #otono'], [Network::Instagram], PostStatus::Published);
        $this->mixed = $this->post(['text' => 'Mixta publicada #otono'], $both, PostStatus::Published);
        $this->draft = $this->post(['text' => 'Mixta en borrador', 'approval_status' => Post::APPROVAL_PENDING, 'approval_signature' => 'firma-1',
            'approval_requested_at' => now()], $both, PostStatus::Draft);
        $this->scheduled = $this->post(['text' => 'Mixta programada'], $both, PostStatus::Scheduled);
        $this->target($this->scheduled, Network::Instagram)->forceFill(['manual' => true, 'manual_notified_at' => now()])->save();
        $this->only = $this->post(['text' => self::SENTINEL.' solo YouTube #'.self::SENTINEL], [Network::YouTube], PostStatus::Scheduled);
        $this->mixedTrashed = $this->post(['text' => 'Mixta en la papelera'], $both, PostStatus::Draft);
        $this->onlyTrashed = $this->post(['text' => self::SENTINEL.' en la papelera'], [Network::YouTube], PostStatus::Draft);
        foreach ([$this->own, $this->mixed] as $post) {
            $this->target($post, Network::Instagram)->forceFill(['published_at' => '2026-12-03 10:00:00', 'external_id' => 'ig-'.$post->id,
                'external_url' => 'https://www.instagram.com/reel/propio/'])->save();
        }
        $this->target($this->mixed, Network::YouTube)->forceFill(['status' => PostStatus::Failed, 'published_at' => '2026-12-03 10:00:00', 'external_id' => self::SENTINEL,
            'external_url' => 'https://www.youtube.com/watch?v='.self::SENTINEL, 'error_message' => self::SENTINEL.' rechazó el vídeo', 'error_code' => self::SENTINEL])->save();
        $this->mixed->forceFill(['status' => PostStatus::Failed])->saveQuietly();
        $this->published = $this->post(['text' => self::SENTINEL.' publicada #otono #'.self::SENTINEL], [Network::YouTube], PostStatus::Published);
        $this->target($this->published, Network::YouTube)->forceFill(['published_at' => '2026-12-04 10:00:00', 'external_id' => self::SENTINEL.'2',
            'external_url' => 'https://www.youtube.com/watch?v='.self::SENTINEL.'2'])->save();
        $this->mixedTrashed->delete();
        $this->onlyTrashed->delete();
    }

    private function queues(): void
    {
        $targets = fn (bool $withInstagram) => [
            ...($withInstagram ? [['account_id' => $this->ig->id, 'content_type' => ContentType::InstagramReel->value]] : []),
            ['account_id' => $this->yt->id, 'content_type' => ContentType::YouTubeVideo->value, 'text' => self::SENTINEL],
        ];
        $series = fn (bool $mixed) => PostSeries::create(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'frequency' => 'diaria', 'time_local' => '10:00',
            'starts_on' => '2026-12-20', 'status' => PostSeries::ACTIVE, 'last_error' => self::SENTINEL.' sin cupo', 'last_error_at' => now(),
            'payload' => ['text' => $mixed ? 'Serie mixta' : self::SENTINEL, 'media' => [$this->video->id], 'targets' => $targets($mixed)]]);
        $autolist = fn (bool $mixed) => $this->save(new Autolist, ['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'name' => $mixed ? 'Cola mixta' : 'Cola '.self::SENTINEL,
            'targets' => $targets($mixed), 'slots' => [['day' => 1, 'time' => '10:00']], 'last_error' => self::SENTINEL.' sin cupo']);
        $this->mixedSeries = $series(true);
        $this->onlySeries = $series(false);
        $this->mixedAutolist = $autolist(true);
        $this->onlyAutolist = $autolist(false);
    }

    private function community(): void
    {
        $comment = fn (SocialAccount $account, string $text) => InboxComment::factory()->create(['user_id' => $this->user->id, 'brand_id' => $this->brand->id,
            'social_account_id' => $account->id, 'network' => $account->network, 'text' => $text, 'author_name' => $text.' autor',
            'post_target_id' => $this->target($this->mixed, $account->network)->id]);
        $this->igComment = $comment($this->ig, 'Comentario de Instagram');
        $this->ytComment = $comment($this->yt, self::SENTINEL.' comentario');
        $competitor = function (SocialAccount $account, string $username, int $followers): Competitor {
            $row = new Competitor;
            $row->forceFill(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'social_account_id' => $account->id, 'network' => $account->network,
                'username' => $username, 'name' => $username])->save();
            foreach (['2026-12-01', '2026-12-07'] as $day) {
                CompetitorSnapshot::create(['user_id' => $this->user->id, 'competitor_id' => $row->id, 'date' => $day, 'followers_count' => $followers, 'media_count' => 3]);
            }

            return $row;
        };
        $competitor($this->ig, 'rival', 500);
        $this->ytCompetitor = $competitor($this->yt, self::SENTINEL.'_rival', 8422842);
    }

    private function metrics(): void
    {
        foreach ([[$this->ig, 10, 100], [$this->yt, 7311731, 8422842]] as [$account, $views, $followers]) {
            foreach (range(1, 7) as $day) {
                AccountSnapshot::create(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'social_account_id' => $account->id, 'network' => $account->network,
                    'date' => sprintf('2026-12-%02d', $day), 'metrics' => array_merge(Metric::blankAccount(), [Metric::VIEWS => $views, Metric::FOLLOWERS => $followers]),
                    'collected_at' => now(), 'settled_at' => now()]);
            }
        }
        foreach ([[$this->own, $this->ig, 21, 9], [$this->mixed, $this->ig, 22, 8], [$this->mixed, $this->yt, 7311731, 8422842], [$this->published, $this->yt, 7311731, 8422842]] as [$post, $account, $views, $interactions]) {
            PostMetricSnapshot::create(['user_id' => $this->user->id, 'post_target_id' => $this->target($post, $account->network)->id, 'social_account_id' => $account->id,
                'network' => $account->network, 'date' => '2026-12-07', 'metrics' => [Metric::VIEWS => $views, Metric::INTERACTIONS => $interactions]]);
        }
    }
}
