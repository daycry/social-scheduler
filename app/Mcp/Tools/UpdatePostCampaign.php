<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\Campaign;
use App\Models\Post;
use App\Models\User;
use App\Services\PostService;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('update_post_campaign')]
#[Description('Asigna o quita la campana de una publicacion (campaign_id de list_campaigns; null = quitarla). Funciona aunque la publicacion ya este publicada o en vuelo y no toca sus destinos. La campana debe ser de la misma marca y no estar archivada.')]
class UpdatePostCampaign extends SchedulerTool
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
            'campaign_id' => $schema->string()->format(PublicId::FORMAT)->nullable()->description('UUID de la campaña (list_campaigns); null = quitar la campana')->required(),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'post_id' => ['required', PublicId::FORMAT],
            'campaign_id' => ['present', 'nullable', PublicId::FORMAT],
        ]);
        $post = $this->owned(Post::class, $user, $data['post_id'], 'post_id', 'Publicacion');

        return $this->presentPost(app(PostService::class)->updateCampaign($user, $post, PublicId::resolve(Campaign::ownedBy($user->id)->where('brand_id', $post->brand_id), $data['campaign_id'], 'campaign_id')));
    }
}
