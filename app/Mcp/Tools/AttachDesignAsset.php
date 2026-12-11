<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Studio\StudioAssets;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('attach_design_asset')]
#[Description('Registra una imagen, vídeo o audio validado de tu biblioteca en la marca. También permite guardar explícitamente cada media_id de una exportación lista. Usa el ID devuelto como asset_id en el documento. Para obtener un ID nuevo usa import_media_from_url seguido de list_media, o manage_studio_audio para audio. Requiere designs:write.')]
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
        return $this->brandSchema($schema) + ['media_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del recurso multimedia')->required()];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['media_id' => ['required', PublicId::FORMAT]]);
        $brand = $this->brandFrom($request, $user);
        $assets = app(StudioAssets::class);
        $asset = $assets->attach($user, $brand, $this->owned(MediaAsset::class, $user, $data['media_id'], 'media_id', 'Recurso', masculine: true)->id);

        return $assets->present($brand, $asset) + ['file_url' => route('api.studio.assets.file', ['brand' => $brand, 'media' => $asset->uuid], false)];
    }
}
