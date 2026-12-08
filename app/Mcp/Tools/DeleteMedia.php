<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\MediaUploadService;
use App\Support\PublicId;
use DomainException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Sanctum\Exceptions\MissingAbilityException;

#[Name('delete_media')]
#[Description('Borra un fichero propio libre con media:write. Es irreversible. Para borrarlo desde Recursos, indica también brand_id y concede designs:write. Un conflicto 409 explica dónde se usa y conserva el fichero.')]
#[IsDestructive]
class DeleteMedia extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::MEDIA_WRITE;
    }

    protected function resource(): string
    {
        return 'media';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'media_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del fichero.')->required(),
            'brand_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la marca desde cuyos Recursos se borra.'),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['media_id' => ['required', PublicId::FORMAT], 'brand_id' => ['sometimes', 'required', PublicId::FORMAT]]);
        $brand = null;
        if (isset($data['brand_id'])) {
            if (! $user->tokenCan(Abilities::DESIGNS_WRITE)) {
                throw new MissingAbilityException(Abilities::DESIGNS_WRITE);
            }
            $brand = $this->brandFrom($request, $user);
        }
        $media = $this->owned(MediaAsset::class, $user, $data['media_id'], 'media_id', 'Archivo', true);
        try {
            app(MediaUploadService::class)->delete($media, $brand);
        } catch (DomainException $e) {
            abort(409, $e->getMessage());
        }

        return ['id' => $media->uuid, 'deleted' => true];
    }
}
