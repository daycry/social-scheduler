<?php

namespace App\Services;

use App\Enums\Audience;
use App\Enums\PostStatus;
use App\Exceptions\PostStateConflict;
use App\Exceptions\PostValidationException;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use App\Models\User;
use App\Support\Ownership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Papelera de publicaciones (PA-06). Enviar a la papelera es el `PostService::delete` de siempre (soft delete): el
 * lock de destinos sigue rechazando lo publicado o en vuelo. Una publicacion en la papelera NO se publica: el despachador,
 * la recuperacion y el publicador consultan `Post` y el soft delete la excluye.
 */
class TrashService
{
    public function __construct(private readonly PostService $posts) {}

    /** Dias que una publicacion permanece en la papelera antes de purgarse. */
    public const RETENTION_DAYS = 30;

    /**
     * Papelera del usuario, la mas reciente primero (orden total por id).
     *
     * @return Builder<Post>
     */
    public function query(User $user, Audience $audience = Audience::Web): Builder
    {
        return Post::ownedBy($user->id)->onlyTrashed()->visibleTo($audience)->with(['brand:id,name,timezone', 'targets'])->orderByDesc('deleted_at')->orderByDesc('id');
    }

    /**
     * Fila de la papelera para la web y el MCP.
     *
     * @return array<string, mixed>
     */
    public function present(Post $p, Audience $audience = Audience::Web): array
    {
        $webOnly = $p->hiddenNetworksFor($audience);

        return [
            'id' => $p->uuid,
            'brand' => $p->brand?->name,
            'text' => $p->text,
            'networks' => $p->targetsFor($audience)->pluck('network')->map(fn ($n) => $n->value)->unique()->values()->all(),
            'deleted_at' => $p->deleted_at?->toIso8601String(),
            'days_left' => max(0, self::RETENTION_DAYS - (int) $p->deleted_at?->diffInDays(now())),
        ] + ($webOnly === [] ? [] : ['web_only_networks' => $webOnly]);
    }

    public function trash(User $user, Post $post): void
    {
        $this->posts->delete($user, $post);
    }

    /**
     * Saca una publicacion de la papelera. Si estaba programada y su hora ya paso, vuelve a BORRADOR: restaurar
     * nunca puede disparar una publicacion inmediata sin que el usuario la reprograme.
     */
    public function restore(User $user, Post $post): Post
    {
        $this->assertTrashed($user, $post);

        // Restaurar y, si procede, volver a borrador en UNA transaccion: nunca queda un post vivo y vencido entre ambos pasos
        // (el despachador no lo ve a medias). Los destinos ya pasan a borrador al enviarse a la papelera; esto cubre las filas antiguas.
        return DB::transaction(function () use ($user, $post) {
            $post->restore();
            $post = Post::withoutUserScope()->findOrFail($post->id);

            if ($post->targets()->where('status', 'programada')->exists() && ($post->scheduled_at === null || $post->scheduled_at->lte(now()))) {
                $post = $this->posts->unschedule($user, $post);
            }

            return $post;
        });
    }

    /** Elimina para siempre una publicacion de la papelera. */
    public function forceDelete(User $user, Post $post): void
    {
        $this->assertTrashed($user, $post);
        $this->purgeOne($post);
    }

    /**
     * Purga lo que lleva mas de `$days` dias en la papelera (todos los usuarios; comando programado). Se salta lo que tenga
     * destinos en vuelo (no deberia haberlos).
     *
     * @return int publicaciones eliminadas
     */
    public function purgeOlderThan(int $days = 30): int
    {
        $count = 0;

        Post::withoutUserScope()->onlyTrashed()->where('deleted_at', '<', now()->subDays($days))
            ->chunkById(100, function ($posts) use (&$count) {
                foreach ($posts as $post) {
                    if ($this->purgeOne($post)) {
                        $count++;
                    }
                }
            });

        return $count;
    }

    private function purgeOne(Post $post): bool
    {
        return DB::transaction(function () use ($post) {
            $inFlight = PostTarget::withoutUserScope()->where('post_id', $post->id)->lockForUpdate()->get()
                ->contains(fn (PostTarget $t) => $t->status === PostStatus::Publishing
                    || ($t->status === PostStatus::Processing && $t->social_account_id !== null
                        && SocialAccount::withoutUserScope()->whereKey($t->social_account_id)->where('status', SocialAccount::STATUS_ACTIVE)->exists()));

            if ($inFlight) {
                return false;
            }

            $post->forceDelete();

            return true;
        });
    }

    private function assertTrashed(User $user, Post $post): void
    {
        if (! Ownership::matches($post, $user)) {
            throw new PostValidationException(['post' => ['La publicación no pertenece al usuario.']]);
        }

        if (! $post->trashed()) {
            throw new PostStateConflict('La publicación no está en la papelera.');
        }
    }
}
