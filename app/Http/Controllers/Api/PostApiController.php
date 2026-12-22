<?php

namespace App\Http\Controllers\Api;

use App\Enums\Audience;
use App\Enums\PostStatus;
use App\Exceptions\PostStateConflict;
use App\Http\Requests\PostRequest;
use App\Models\Brand;
use App\Models\Post;
use App\Models\PostTarget;
use App\Services\AuditLog;
use App\Services\ExternalAccess;
use App\Services\PostPresenter;
use App\Services\PostService;
use App\Support\CursorPage;
use App\Support\Ownership;
use App\Support\TargetMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * API REST de publicaciones (T-17): el mismo contrato que el compositor web y el MCP (`PostRequest` + `PostService` + `PostPresenter`).
 * `media` es la media comun y `targets[].media` la propia de cada destino (null/ausente = hereda la comun).
 */
class PostApiController extends ApiController
{
    public function __construct(AuditLog $auditLog, private readonly PostService $posts, private readonly PostPresenter $presenter)
    {
        parent::__construct($auditLog);
    }

    public function show(Request $request, Post $post): JsonResponse
    {
        Ownership::assert($post, $request->user());

        return $this->respond($request, 'get_post', 'post', $post->id, function () use ($request, $post) {
            $this->recordBrand($request, $post->brand);
            ExternalAccess::assertReadable($post);

            return $this->present($post);
        });
    }

    /** Publicaciones de la marca, las mas recientes primero, con el contrato de cursor comun (`limit`, `cursor`, `has_more`, `next_cursor`). */
    public function index(Request $request, string $brand): JsonResponse
    {
        $brand = $this->ownedBrand($request, $brand);
        $filters = $request->validate(CursorPage::RULES + ['status' => ['nullable', Rule::enum(PostStatus::class)]]);
        $query = Post::ownedBy($request->user()->id)->where('brand_id', $brand->id)
            ->visibleTo(Audience::External)
            ->when(isset($filters['status']), fn ($q) => $q->withStatusFor(PostStatus::from($filters['status']), Audience::External))
            ->with(['brand', 'campaign', 'series', 'targets.account', 'targets.mediaItems', 'media'])->latest('id');
        [$rows, $page] = CursorPage::fetch($query, $filters['limit'] ?? null, $filters['cursor'] ?? null, 'posts:u'.$request->user()->id.':b'.$brand->id);
        $this->audit($request, 'list_posts', AuditLog::OK, 'brand', $brand->id);

        $mediaUuids = TargetMedia::publicIds($rows);

        return response()->json(['posts' => $rows->map(fn (Post $p) => $this->presenter->present($p, Audience::External, $mediaUuids))->values()->all()] + $page);
    }

    public function store(Request $request, string $brand): JsonResponse
    {
        $brand = $this->ownedBrand($request, $brand);

        return $this->respond($request, 'create_post', 'post', null, fn () => $this->present($this->posts->create($request->user(), $brand, $this->validated($request, $request->all()))), 201);
    }

    /** Borra una publicacion aun no publicada (como `delete_post` del MCP y la papelera de la web). */
    public function destroy(Request $request, Post $post): JsonResponse
    {
        Ownership::assert($post, $request->user());

        return $this->respond($request, 'delete_post', 'post', $post->id, function () use ($request, $post) {
            ExternalAccess::assertWritable($post);
            $this->posts->delete($request->user(), $post);

            return ['id' => $post->uuid, 'deleted' => true];
        });
    }

    /** Cancela la programacion: la publicacion pendiente vuelve a borrador. */
    public function cancel(Request $request, Post $post): JsonResponse
    {
        Ownership::assert($post, $request->user());

        return $this->respond($request, 'cancel_post', 'post', $post->id, function () use ($request, $post) {
            ExternalAccess::assertWritable($post);
            // Cancelar solo tiene sentido con algo programado: un borrador (ya cancelado) no admite la operacion.
            if ($post->status === PostStatus::Draft) {
                throw new PostStateConflict('La publicación ya es un borrador: no hay programación que cancelar.');
            }

            return $this->present($this->posts->unschedule($request->user(), $post));
        });
    }

    /** Publica ya un borrador o una programada: se valida como al programar y se encola al instante. */
    public function publish(Request $request, Post $post): JsonResponse
    {
        Ownership::assert($post, $request->user());

        return $this->respond($request, 'publish_post_now', 'post', $post->id, function () use ($request, $post) {
            ExternalAccess::assertWritable($post);

            return $this->present($this->posts->publishNow($request->user(), $post, Audience::External));
        }, 202);
    }

    /**
     * PUT reemplaza el post entero; PATCH fusiona los UUID enviados sobre el estado actual y valida el resultado con el mismo `PostRequest`. Solo `notes` y `campaign_id` tambien se aceptan en un post ya publicado.
     */
    public function update(Request $request, Post $post): JsonResponse
    {
        Ownership::assert($post, $request->user());

        return $this->respond($request, 'update_post', 'post', $post->id, fn () => $this->present($this->applyUpdate($request, $post)));
    }

    /** @return array<string, mixed> */
    private function present(Post $post): array
    {
        return $this->presenter->present($post, Audience::External);
    }

    private function applyUpdate(Request $request, Post $post): Post
    {
        $user = $request->user();
        ExternalAccess::assertWritable($post);
        if ($request->isMethod('PATCH')) {
            $sent = $request->all();
            if ($sent !== [] && array_diff(array_keys($sent), ['notes', 'campaign_id']) === []) {
                $sent = PostRequest::internalPayload($user, Validator::make($sent, array_intersect_key((new PostRequest)->rules(), $sent))->validate());
                if (array_key_exists('notes', $sent)) {
                    $post = $this->posts->updateNotes($user, $post, $sent['notes']);
                }
                if (array_key_exists('campaign_id', $sent)) {
                    $post = $this->posts->updateCampaign($user, $post, $sent['campaign_id'] === null || $sent['campaign_id'] === '' ? null : (int) $sent['campaign_id']);
                }

                return $post;
            }

            return $this->posts->update($user, $post, $this->validated($request, array_replace($this->current($post), $sent)), audience: Audience::External);
        }

        return $this->posts->update($user, $post, $this->validated($request, $request->all()), audience: Audience::External);
    }

    /**
     * El post como entrada de `PostService::update()`: la base de un PATCH.
     *
     * @return array<string, mixed>
     */
    private function current(Post $post): array
    {
        $tz = Brand::withoutUserScope()->whereKey($post->brand_id)->value('timezone') ?: 'UTC';

        $mediaUuids = TargetMedia::publicIds(collect([$post]));

        return [
            'text' => $post->text,
            'notes' => $post->notes,
            'campaign_id' => $post->campaign?->uuid,
            'schedule' => $post->status !== PostStatus::Draft,
            'scheduled_at' => $post->scheduled_at?->copy()->setTimezone($tz)->format('Y-m-d\TH:i'),
            'media' => $post->media()->pluck('media_assets.uuid')->all(),
            'targets' => $post->targets()->with('account')->get()->map(fn (PostTarget $t) => [
                'account_id' => $t->account?->uuid, 'content_type' => $t->content_type->value, 'options' => $t->options ?? [],
                'text' => $t->text, 'first_comment' => $t->first_comment, 'media' => TargetMedia::publicReferences($t->media, $mediaUuids), 'manual' => $t->manual,
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $input): array
    {
        $data = PostRequest::internalPayload($request->user(), Validator::make($input, (new PostRequest)->rules())->validate());
        ExternalAccess::assertTargets($request->user(), $data['targets'] ?? null);

        return $data;
    }
}
