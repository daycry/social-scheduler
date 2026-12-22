<?php

namespace App\Mcp\Tools;

use App\Enums\Audience;
use App\Mcp\Abilities;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use App\Services\PostWorkflowActions;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('mark_post_published')]
#[Description('Marca como publicado un destino que ya está en la red: uno manual (targets[].manual=true) que publicaste a mano, o uno fallido cuyo envío no se pudo comprobar (targets[].may_be_published=true). url es opcional y debe empezar por https://. Idempotente. target_id sale en get_post.')]
class MarkPostPublished extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::POSTS_WRITE;
    }

    protected function resource(): ?string
    {
        return 'post';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['post_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la publicación')->required(), 'target_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del destino (targets[].target_id de get_post)')->required(), 'url' => $schema->string()->description('URL https de la publicación (opcional)')];
    }

    protected function run(Request $request, User $user): array
    {
        $actions = app(PostWorkflowActions::class);

        $postId = $this->owned(Post::class, $user, $request->get('post_id'), 'post_id', 'Publicación')->id;

        return $actions->markPublished($user, Audience::External, $postId, PublicId::query(PostTarget::withoutUserScope()->where('post_id', $postId), $request->get('target_id'), 'target_id')->firstOrFail()->id, $request->get('url'));
    }
}
