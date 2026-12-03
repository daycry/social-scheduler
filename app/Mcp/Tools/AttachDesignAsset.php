<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\User;
use App\Services\Studio\StudioAssets;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('attach_design_asset')]
#[Description('Registra una imagen, vídeo o audio validado de tu biblioteca en la marca. Usa el ID devuelto como asset_id en el documento. Para obtener un ID nuevo usa import_media_from_url seguido de list_media, o manage_studio_audio para audio. Requiere designs:write.')]
class AttachDesignAsset extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::DESIGNS_WRITE;
    }

    protected function resource(): ?string
    {
        return 'brand';
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->brandSchema($schema) + ['media_id' => $schema->integer()->min(1)->required()];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['media_id' => ['required', 'integer', 'min:1']]);
        $brand = $this->brandFrom($request, $user);
        $assets = app(StudioAssets::class);
        $asset = $assets->attach($user, $brand, (int) $data['media_id']);

        return $assets->present($brand, $asset) + ['file_url' => route('api.studio.assets.file', ['brand' => $brand, 'media' => $asset->id], false)];
    }
}
