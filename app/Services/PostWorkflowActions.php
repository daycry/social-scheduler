<?php

namespace App\Services;

use App\Enums\Audience;
use App\Models\Brand;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\PostTarget;
use App\Models\User;
use App\Support\Ownership;
use App\Support\PublicId;

/**
 * Acciones del flujo de publicacion (T-19) con UNA sola forma de entrada y de salida: web, API REST y MCP las llaman aqui, asi
 * que la paridad es estructural (misma autorizacion, mismos servicios, mismo JSON). Un recurso ajeno lanza 404 como uno inexistente.
 * `$audience` dice quien pregunta: fuera de la web no se ven ni se tocan las redes que solo se gestionan alli (`ExternalAccess`, 403).
 */
class PostWorkflowActions
{
    /** Publicar igualmente puede duplicar: exige decir que destino. */
    public const RETRY_RULES = [
        'force' => ['sometimes', 'boolean'],
        'target_id' => ['nullable', PublicId::FORMAT, 'required_if_accepted:force'],
    ];

    public const RETRY_MESSAGES = ['target_id.required_if_accepted' => 'Indica qué destino quieres publicar igualmente (target_id).'];

    public function __construct(
        private readonly ApprovalService $approvals,
        private readonly PostService $posts,
        private readonly PostPresenter $presenter,
        private readonly ManualPublishService $manual,
        private readonly SeriesService $series,
        private readonly BatchService $batches,
        private readonly IdempotencyService $idempotency,
        private readonly BrandCollaboration $collab,
    ) {}

    /** @return array<string, mixed> */
    public function pending(User $user, Audience $audience): array
    {
        return ['pending' => array_map(fn (Post $p) => $this->approvals->present($p, $audience), $this->approvals->pendingFor($user, $audience))];
    }

    /** @return array<string, mixed> */
    public function requestApproval(User $user, Audience $audience, int $post): array
    {
        return $this->decision($this->approvals->request($user, $this->writable($user, $audience, $post)), $audience);
    }

    /** @return array<string, mixed> */
    public function approve(User $user, Audience $audience, int $post, mixed $signature = null): array
    {
        return $this->decision($this->approvals->approve($user, $this->decidable($user, $audience, $post), $signature), $audience);
    }

    /** @return array<string, mixed> */
    public function reject(User $user, Audience $audience, int $post, mixed $comment, mixed $signature = null): array
    {
        return $this->decision($this->approvals->reject($user, $this->decidable($user, $audience, $post), $comment, $signature), $audience);
    }

    /** @return array<string, mixed> */
    public function manualContent(User $user, Audience $audience, int $post): array
    {
        $model = $this->owned($user, $post);
        ExternalAccess::assertReadable($model, $audience);

        return ['post_id' => $model->uuid, 'targets' => $this->manual->content($user, $model, $audience)];
    }

    /** @return array<string, mixed> */
    public function markPublished(User $user, Audience $audience, int $post, int $target, mixed $url): array
    {
        $model = $this->writable($user, $audience, $post);
        $row = PostTarget::withoutUserScope()->where('post_id', $model->id)->find($target);
        Ownership::ensure($row !== null);
        $done = $this->manual->markPublished($user, $model, $row, $url);

        return ['post' => $this->presenter->present($model->fresh(), $audience), 'target' => ['id' => $done->uuid, 'status' => $done->status->value, 'external_url' => $done->external_url]];
    }

    /**
     * @param  array{target_id?: ?string, force?: bool}  $data  validado con `RETRY_RULES`: solo ese destino, y «Publicar igualmente» (sin comprobar el envio anterior)
     * @return array<string, mixed>
     */
    public function retry(User $user, Audience $audience, int $post, array $data): array
    {
        $model = $this->writable($user, $audience, $post);
        $only = null;
        if (isset($data['target_id'])) {
            $only = PostTarget::withoutUserScope()->where('post_id', $model->id)->where('uuid', $data['target_id'])->first();
            Ownership::ensure($only !== null);
        }
        $result = $this->posts->retryFailed($user, $model, $only, (bool) ($data['force'] ?? false));

        return ['post' => $this->presenter->present($result['post'], $audience), 'retried' => $result['retried'], 'skipped' => $result['skipped']];
    }

    /**
     * @param  array<string, mixed>  $input  action, post_ids, shift_days, shift_hours, comment
     * @return array{result: array<string, mixed>, replayed: bool}
     */
    public function batch(User $user, Audience $audience, array $input, ?string $key): array
    {
        $input = array_intersect_key($input, array_flip(['action', 'post_ids', 'shift_days', 'shift_hours', 'comment', 'signatures']));

        // La respuesta guardada depende de quién la pidió: la de la web puede llevar datos que un cliente externo no recibe.
        $scope = $audience === Audience::Web ? 'post-batch' : 'post-batch:'.$audience->value;

        return $this->idempotency->run($user, $scope, $key, $input, fn () => $this->batches->run($user, $input, $audience));
    }

    /** @return array<string, mixed> */
    public function seriesIndex(User $user, Audience $audience): array
    {
        return ['series' => $this->series->presentMany($this->series->latest($user, $audience), $audience)];
    }

    /** @return array<string, mixed> */
    public function seriesShow(User $user, Audience $audience, int $series): array
    {
        $model = $this->ownedSeries($user, $series);
        ExternalAccess::assertReadable($model, $audience);

        return ['series' => $this->series->present($model, $audience)];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function seriesStore(User $user, Audience $audience, array $input): array
    {
        $brand = $this->ownedBrand($user, (int) ($input['brand_id'] ?? 0));
        ExternalAccess::assertTargets($user, $input['targets'] ?? null, $audience);

        return ['series' => $this->series->present($this->series->create($user, $brand, $input), $audience)];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function seriesUpdate(User $user, Audience $audience, int $series, array $input): array
    {
        $model = $this->writableSeries($user, $audience, $series);
        ExternalAccess::assertTargets($user, $input['targets'] ?? null, $audience);

        return ['series' => $this->series->present($this->series->update($user, $model, $input), $audience)];
    }

    /** @return array<string, mixed> */
    public function seriesCancel(User $user, Audience $audience, int $series): array
    {
        return ['series' => $this->series->present($this->series->cancel($user, $this->writableSeries($user, $audience, $series)), $audience)];
    }

    /** @return array<string, mixed> */
    public function seriesRecover(User $user, Audience $audience, int $series): array
    {
        $model = $this->writableSeries($user, $audience, $series);
        $created = $this->series->recover($user, $model);

        return ['recovered' => $created, 'series' => $this->series->present($model->fresh(), $audience)];
    }

    /** @return array<string, mixed> */
    public function collaborators(User $user, int $brand): array
    {
        return ['collaborators' => $this->collab->list($user, $this->ownedBrand($user, $brand))];
    }

    /** @return array<string, mixed> respuesta uniforme: no revela si el email existe */
    public function invite(User $user, int $brand, mixed $email, mixed $role): array
    {
        $this->collab->invite($user, $this->ownedBrand($user, $brand), $email, $role);

        return ['message' => BrandCollaboration::INVITE_MESSAGE];
    }

    /** @return array<string, mixed> */
    public function revoke(User $user, int $brand, int $collaborator): array
    {
        $this->collab->revoke($user, $this->ownedBrand($user, $brand), $collaborator);

        return ['revoked' => true];
    }

    // ------------------------------------------------------------------ internals

    /** @return array<string, mixed> */
    private function decision(Post $post, Audience $audience): array
    {
        $fresh = $post->fresh(['brand', 'targets', 'media']);

        return ['post' => $this->approvals->present($fresh, $audience) + ['status' => $fresh->statusFor($audience)->value]];
    }

    private function owned(User $user, int $post): Post
    {
        $model = Post::ownedBy($user->id)->find($post);
        Ownership::assert($model, $user);

        return $model;
    }

    /** La publicacion que se va a cambiar. */
    private function writable(User $user, Audience $audience, int $post): Post
    {
        $model = $this->owned($user, $post);
        ExternalAccess::assertWritable($model, $audience);

        return $model;
    }

    /** La publicacion que se aprueba o rechaza: la decide su propietario o un aprobador de la marca. */
    private function decidable(User $user, Audience $audience, int $post): Post
    {
        $model = $this->approvals->findForDecision($user, $post);
        ExternalAccess::assertWritable($model, $audience);

        return $model;
    }

    private function writableSeries(User $user, Audience $audience, int $series): PostSeries
    {
        $model = $this->ownedSeries($user, $series);
        ExternalAccess::assertWritable($model, $audience);

        return $model;
    }

    private function ownedSeries(User $user, int $series): PostSeries
    {
        $model = PostSeries::ownedBy($user->id)->find($series);
        Ownership::assert($model, $user);

        return $model;
    }

    private function ownedBrand(User $user, int $brand): Brand
    {
        $model = Brand::ownedBy($user->id)->find($brand);
        Ownership::assert($model, $user);

        return $model;
    }
}
