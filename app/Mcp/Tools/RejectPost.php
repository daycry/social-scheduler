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

#[Name('reject_post')]
#[Description('Rechaza una publicación pendiente con un comentario obligatorio: sigue en borrador y el propietario la edita y vuelve a pedir la aprobación. Solo el propietario o un aprobador de la marca.')]
class RejectPost extends SchedulerTool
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
        return ['post_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la publicación')->required(), 'comment' => $schema->string()->description('Motivo del rechazo (obligatorio, hasta 2000 caracteres)')->required(), 'signature' => $schema->string()->description('content_signature revisada; si el contenido cambió responde 409')->required()];
    }

    protected function run(Request $request, User $user): array
    {
        $actions = app(PostWorkflowActions::class);

        $postId = PublicId::query(Post::withoutUserScope(), $request->get('post_id'), 'post_id')->firstOrFail()->id;

        return $actions->reject($user, Audience::External, $postId, $request->get('comment'), $request->get('signature'));
    }
}
