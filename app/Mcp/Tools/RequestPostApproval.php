<?php

namespace App\Mcp\Tools;

use App\Enums\Audience;
use App\Mcp\Abilities;
use App\Models\Post;
use App\Models\User;
use App\Services\PostWorkflowActions;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('request_post_approval')]
#[Description('Pide la aprobación de una publicación propia: pasa a pendiente (un post programado vuelve a borrador) y no se programa ni publica hasta que se apruebe. Idempotente.')]
class RequestPostApproval extends SchedulerTool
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

        $postId = $this->owned(Post::class, $user, $request->get('post_id'), 'post_id', 'Publicación')->id;

        return $actions->requestApproval($user, Audience::External, $postId);
    }
}
