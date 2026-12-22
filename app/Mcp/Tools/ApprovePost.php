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

#[Name('approve_post')]
#[Description('Aprueba una publicación pendiente. Solo el propietario o un aprobador invitado de la marca; otra persona recibe 404. Idempotente. Tras aprobar, el propietario la programa con update_post.')]
class ApprovePost extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::POSTS_APPROVE;
    }

    protected function resource(): ?string
    {
        return 'post';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['post_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la publicación')->required(), 'signature' => $schema->string()->description('content_signature de la publicación tal como la revisaste (list_pending_approvals); si el contenido cambió responde 409')->required()];
    }

    protected function run(Request $request, User $user): array
    {
        $actions = app(PostWorkflowActions::class);

        $postId = PublicId::query(Post::withoutUserScope(), $request->get('post_id'), 'post_id')->firstOrFail()->id;

        return $actions->approve($user, Audience::External, $postId, $request->get('signature'));
    }
}
