<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\Post;
use App\Models\User;
use App\Services\PostWorkflowActions;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('retry_post')]
#[Description('Reintenta los destinos con error de una publicacion propia. Idempotente: lo que ya esta en curso, programado o publicado no se toca, asi que nunca publica dos veces.')]
class RetryPost extends SchedulerTool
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
        return ['post_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la publicación')->required()];
    }

    protected function run(Request $request, User $user): array
    {
        $actions = app(PostWorkflowActions::class);

        $postId = $this->owned(Post::class, $user, $request->get('post_id'), 'post_id', 'Publicacion')->id;

        return $actions->retry($user, $postId);
    }
}
