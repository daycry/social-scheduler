<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\User;
use App\Services\PostService;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create_post')]
#[Description('Crea una publicación en una marca: borrador (schedule=false) o programada (schedule=true, fecha futura). Se valida igual que en la web (límites y media por red, también con el texto propio de cada destino en targets[].text y su media propia en targets[].media).')]
class CreatePost extends SchedulerTool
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
        return $this->brandSchema($schema, 'Marca de la publicación (obligatoria)') + $this->payloadSchema($schema);
    }

    protected function run(Request $request, User $user): array
    {
        $brand = $this->brandFrom($request, $user);
        $data = $this->validatedPayload($request, ['brand_id' => ['nullable', PublicId::FORMAT], 'brand' => ['nullable', 'string', 'max:255']]);
        unset($data['brand_id'], $data['brand']);

        return $this->presentPost(app(PostService::class)->create($user, $brand, $data));
    }
}
