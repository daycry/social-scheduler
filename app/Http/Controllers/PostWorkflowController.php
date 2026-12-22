<?php

namespace App\Http\Controllers;

use App\Enums\Audience;
use App\Exceptions\InvalidPostTransition;
use App\Exceptions\OwnershipException;
use App\Exceptions\PostStateConflict;
use App\Exceptions\PostValidationException;
use App\Http\Requests\PostRequest;
use App\Http\Requests\RetryPostRequest;
use App\Models\Brand;
use App\Models\BrandCollaborator;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\PostTarget;
use App\Services\AuditLog;
use App\Services\PostWorkflowActions;
use App\Support\PublicId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Aprobaciones, publicacion manual, reintento, series, lotes y colaboradores de marca (T-19). Las MISMAS acciones sirven a la web
 * (sesion) y a la API REST (Sanctum); `PostWorkflowActions` es compartido con el MCP. La autorizacion vive en los servicios
 * (propietario o aprobador), nunca en la ruta: un post ajeno responde 404 igual que uno inexistente.
 */
class PostWorkflowController extends Controller
{
    public function __construct(private readonly PostWorkflowActions $actions, private readonly AuditLog $auditLog) {}

    public function pending(Request $request): JsonResponse
    {
        return $this->guard($request, 'list_pending_approvals', null, fn () => $this->actions->pending($request->user(), Audience::of($request)));
    }

    public function requestApproval(Request $request, string $post): JsonResponse
    {
        return $this->guardPost($request, 'request_post_approval', $post, fn (int $id) => $this->actions->requestApproval($request->user(), Audience::of($request), $id));
    }

    public function approve(Request $request, string $post): JsonResponse
    {
        return $this->guardPost($request, 'approve_post', $post, fn (int $id) => $this->actions->approve($request->user(), Audience::of($request), $id, $request->input('signature')));
    }

    public function reject(Request $request, string $post): JsonResponse
    {
        return $this->guardPost($request, 'reject_post', $post, fn (int $id) => $this->actions->reject($request->user(), Audience::of($request), $id, $request->input('comment'), $request->input('signature')));
    }

    public function manualContent(Request $request, string $post): JsonResponse
    {
        return $this->guardPost($request, 'manual_content', $post, fn (int $id) => $this->actions->manualContent($request->user(), Audience::of($request), $id));
    }

    public function markPublished(Request $request, string $post, string $target): JsonResponse
    {
        return $this->guardPost($request, 'mark_post_published', $post, function (int $id) use ($request, $target): array {
            $targetId = PostTarget::withoutUserScope()->where('post_id', $id)->where('uuid', $target)->value('id');
            abort_if($targetId === null, 404);

            return $this->actions->markPublished($request->user(), Audience::of($request), $id, $targetId, $request->input('url'));
        });
    }

    public function retry(RetryPostRequest $request, string $post): JsonResponse
    {
        return $this->guardPost($request, 'retry_post', $post, fn (int $id) => $this->actions->retry($request->user(), Audience::of($request), $id, $request->validated()));
    }

    public function batch(Request $request): JsonResponse
    {
        // Aprobar o rechazar en lote exige la ability propia en los tokens de la API (las sesiones web no llevan token).
        if ($request->routeIs('api.*') && in_array($request->input('action'), ['approve', 'reject'], true) && ! $request->user()->tokenCan('posts:approve')) {
            return response()->json(['message' => 'Falta el permiso posts:approve.'], 403);
        }
        $key = $request->header('Idempotency-Key') ?: $request->input('idempotency_key');
        $replayed = false;
        $response = $this->guard($request, 'batch_posts', null, function () use ($request, $key, &$replayed) {
            $run = $this->actions->batch($request->user(), Audience::of($request), $request->all(), is_string($key) ? trim($key) : null);
            $replayed = $run['replayed'];

            return $run['result'] + ['replayed' => $run['replayed']];
        });

        return $response->header('Idempotency-Replayed', $replayed ? 'true' : 'false');
    }

    public function seriesIndex(Request $request): JsonResponse
    {
        return $this->guard($request, 'list_series', null, fn () => $this->actions->seriesIndex($request->user(), Audience::of($request)));
    }

    public function seriesShow(Request $request, string $series): JsonResponse
    {
        $series = PostSeries::ownedBy($request->user()->id)->where('uuid', $series)->firstOrFail()->id;

        return $this->guard($request, 'get_series', null, fn () => $this->actions->seriesShow($request->user(), Audience::of($request), $series));
    }

    /** En la API la marca va en la ruta (`brands/{brand}/series`) y manda sobre cualquier `brand_id` del cuerpo; la web la envia en el cuerpo. */
    public function seriesStore(Request $request, ?string $brand = null): JsonResponse
    {
        $input = $request->all();
        if ($brand !== null) {
            $input['brand_id'] = Brand::ownedBy($request->user()->id)->where('uuid', $brand)->firstOrFail()->id;
        } else {
            $data = $request->validate(['brand_id' => ['required', PublicId::FORMAT]]);
            $input['brand_id'] = Brand::ownedBy($request->user()->id)->where('uuid', $data['brand_id'])->firstOrFail()->id;
        }

        return $this->guard($request, 'create_series', null, fn () => $this->actions->seriesStore($request->user(), Audience::of($request), PostRequest::internalPayload($request->user(), $input)), 201);
    }

    public function seriesUpdate(Request $request, string $series): JsonResponse
    {
        $series = PostSeries::ownedBy($request->user()->id)->where('uuid', $series)->firstOrFail()->id;

        return $this->guard($request, 'update_series', null, fn () => $this->actions->seriesUpdate($request->user(), Audience::of($request), $series, PostRequest::internalPayload($request->user(), $request->all())));
    }

    public function seriesCancel(Request $request, string $series): JsonResponse
    {
        $series = PostSeries::ownedBy($request->user()->id)->where('uuid', $series)->firstOrFail()->id;

        return $this->guard($request, 'cancel_series', null, fn () => $this->actions->seriesCancel($request->user(), Audience::of($request), $series));
    }

    public function seriesRecover(Request $request, string $series): JsonResponse
    {
        $series = PostSeries::ownedBy($request->user()->id)->where('uuid', $series)->firstOrFail()->id;

        return $this->guard($request, 'recover_series', null, fn () => $this->actions->seriesRecover($request->user(), Audience::of($request), $series));
    }

    public function collaborators(Request $request, string $brand): JsonResponse
    {
        $brand = Brand::ownedBy($request->user()->id)->where('uuid', $brand)->firstOrFail()->id;

        return $this->guard($request, 'list_collaborators', null, fn () => $this->actions->collaborators($request->user(), $brand));
    }

    public function invite(Request $request, string $brand): JsonResponse
    {
        $brand = Brand::ownedBy($request->user()->id)->where('uuid', $brand)->firstOrFail()->id;

        return $this->guard($request, 'invite_collaborator', null, fn () => $this->actions->invite($request->user(), $brand, $request->input('email'), $request->input('role')), 202);
    }

    public function revoke(Request $request, string $brand, string $collaborator): JsonResponse
    {
        $brand = Brand::ownedBy($request->user()->id)->where('uuid', $brand)->firstOrFail()->id;
        $collaborator = BrandCollaborator::query()->where('brand_id', $brand)->where('owner_id', $request->user()->id)->where('uuid', $collaborator)->firstOrFail()->id;

        return $this->guard($request, 'revoke_collaborator', null, fn () => $this->actions->revoke($request->user(), $brand, $collaborator));
    }

    private function guardPost(Request $request, string $action, string $uuid, callable $run): JsonResponse
    {
        $postId = Post::withoutUserScope()->where('uuid', $uuid)->value('id');

        return $this->guard($request, $action, $postId, function () use ($postId, $run): array {
            abort_if($postId === null, 404);

            return $run($postId);
        });
    }

    /**
     * Ejecuta la accion, traduce los errores de dominio a HTTP y audita el canal API.
     *
     * @param  callable(): array<string, mixed>  $run
     */
    private function guard(Request $request, string $action, ?int $postId, callable $run, int $status = 200): JsonResponse
    {
        try {
            $result = $run();
        } catch (PostStateConflict $e) {
            $this->audit($request, $action, AuditLog::ERROR, $postId);

            return response()->json(['message' => $e->getMessage()], 409);
        } catch (PostValidationException $e) {
            $this->audit($request, $action, AuditLog::ERROR, $postId);

            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        } catch (InvalidPostTransition $e) {
            $this->audit($request, $action, AuditLog::ERROR, $postId);

            return response()->json(['message' => $e->getMessage()], 409);
        } catch (HttpExceptionInterface|OwnershipException $e) {
            $outcome = $e instanceof OwnershipException || $e->getStatusCode() === 404 ? AuditLog::DENIED : AuditLog::ERROR;
            $this->audit($request, $action, $outcome, $postId);

            throw $e;
        }
        $this->audit($request, $action, AuditLog::OK, $postId);

        return response()->json($result, $status);
    }

    private function audit(Request $request, string $action, string $outcome, ?int $postId): void
    {
        if ($request->routeIs('api.*')) {
            $this->auditLog->record($request->user(), $action, $outcome, 'post', $postId, null, 'api');
        }
    }
}
