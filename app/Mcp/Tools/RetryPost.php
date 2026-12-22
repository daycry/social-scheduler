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

#[Name('retry_post')]
#[Description('Reintenta los destinos con error de una publicación propia. Idempotente: lo que ya está en curso, programado o publicado no se toca, y si un envío anterior pudo salir se comprueba en la red antes de repetirlo. Si la red no deja comprobarlo, el destino falla con targets[].may_be_published=true: pide al usuario que lo mire y usa mark_post_published si ya está, o force=true con target_id para publicarlo igualmente (puede duplicarse).')]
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
        return [
            'post_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la publicación')->required(),
            'target_id' => $schema->string()->format(PublicId::FORMAT)->description('Reintenta solo este destino (targets[].target_id de get_post)'),
            'force' => $schema->boolean()->description('Publica el destino sin comprobar si el envío anterior salió. Solo si el usuario lo confirma; exige target_id'),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $actions = app(PostWorkflowActions::class);
        $data = $request->validate(PostWorkflowActions::RETRY_RULES, PostWorkflowActions::RETRY_MESSAGES);

        $postId = $this->owned(Post::class, $user, $request->get('post_id'), 'post_id', 'Publicación')->id;

        return $actions->retry($user, Audience::External, $postId, $data);
    }
}
