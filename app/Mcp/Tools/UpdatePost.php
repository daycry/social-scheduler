<?php

namespace App\Mcp\Tools;

use App\Enums\Audience;
use App\Mcp\Abilities;
use App\Models\User;
use App\Services\PostService;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('update_post')]
#[Description('Edita una publicación que aún no se ha publicado ni está publicándose: sustituye texto, fecha, media y destinos (con su texto propio, targets[].text; omitirlo vuelve el destino a la plantilla; y su media propia, targets[].media: omitirla vuelve a la media común) por los indicados.')]
class UpdatePost extends SchedulerTool
{
    use PostPayload;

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
        return ['post_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la publicación')->required()] + $this->payloadSchema($schema);
    }

    protected function run(Request $request, User $user): array
    {
        $post = $this->writablePost($user, $request->get('post_id'));
        $data = $this->validatedPayload($request, ['post_id' => ['required', PublicId::FORMAT]]);
        unset($data['post_id']);

        return $this->presentPost(app(PostService::class)->update($user, $post, $data, audience: Audience::External));
    }
}
