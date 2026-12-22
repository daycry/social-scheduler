<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\User;
use App\Services\Media\MediaTransfers;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('download_media')]
#[Description('Pide el enlace de descarga de un archivo propio listo por media_id. Requiere media:read. El enlace caduca y cualquiera que lo tenga puede usarlo. Si no puedes hacer el GET, dale el enlace a la persona.')]
#[IsReadOnly]
class DownloadMedia extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::MEDIA_READ;
    }

    protected function resource(): string
    {
        return 'media';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['media_id' => $schema->string()->format('uuid')->required()];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['media_id' => ['required', 'uuid']]);

        return app(MediaTransfers::class)->download($user, $data['media_id']);
    }
}
