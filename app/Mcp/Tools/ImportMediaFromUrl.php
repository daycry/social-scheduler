<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\User;
use App\Services\MediaUploadService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('import_media_from_url')]
#[Description('Encola la importación de una imagen JPG/PNG/WebP o un vídeo MP4/MOV desde una URL pública. Devuelve media pendiente. Consulta bytes y total con list_media (status=pendiente), el motivo con status=invalido y el ID utilizable con status=listo. Hasta 3 importaciones activas por usuario. Requiere media:write.')]
class ImportMediaFromUrl extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::MEDIA_WRITE;
    }

    protected function resource(): ?string
    {
        return 'media';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'url' => $schema->string()->description('URL publica http o https del archivo (maximo 2048 caracteres)')->required(),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['url' => ['required', 'string', 'max:2048']]);

        // UnsafeUrlException (UrlGuard) es un InvalidArgumentException: la base lo traduce a un mensaje legible y lo audita.
        $asset = app(MediaUploadService::class)->importFromUrl($user, $data['url']);

        return ['asset' => $asset->toPublicArray()];
    }
}
