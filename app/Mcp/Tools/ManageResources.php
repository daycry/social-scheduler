<?php

namespace App\Mcp\Tools;

use App\Http\Requests\ResourceActionRequest;
use App\Http\Requests\ResourceUploadRequest;
use App\Mcp\Abilities;
use App\Models\User;
use App\Services\Media\ResourceLibrary;
use App\Services\Media\ResourceUploads;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('manage_resources')]
#[Description('Organiza los Recursos de una marca propia. list_folders devuelve el árbol. parent_id es el destino (null para raíz). upload reserva cuota y devuelve un ticket: transfiere los bytes, completa si procede y ejecuta attach con los datos devueltos. Una reserva vacía caduca por defecto a las 3 horas (MEDIA_RESERVATION_TTL_HOURS). El valor predeterminado deja al menos una hora de margen tras la vigencia de la URL de subida. El PUT local reinicia ese plazo al empezar. Las subidas con bytes transferidos siguen el plazo de limpieza de pendientes. Reintenta attach con el mismo UUID. El transporte REST requiere media:write. Al renombrar, el nombre cambia en todas las marcas y publicaciones que usan este archivo.')]
class ManageResources extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::RESOURCES_WRITE;
    }

    protected function abilityFor(Request $request): string
    {
        return match ($request->get('action')) {
            'list_folders' => Abilities::MEDIA_READ,
            'upload' => Abilities::RESOURCES_UPLOAD,
            default => $this->ability(),
        };
    }

    protected function resource(): string
    {
        return 'resource';
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->brandSchema($schema) + [
            'action' => $schema->string()->enum([...ResourceLibrary::ACTIONS, 'list_folders', 'upload'])->required(),
            'folder_id' => $schema->string()->format('uuid'),
            'parent_id' => $schema->string()->format('uuid')->nullable(),
            'media_id' => $schema->string()->format('uuid'),
            'name' => $schema->string(),
            'mime' => $schema->string(),
            'size' => $schema->integer(),
            'confirmed' => $schema->boolean(),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        try {
            $brand = $this->brandFrom($request, $user);
        } catch (NotOwned) {
            abort(404);
        }
        $library = app(ResourceLibrary::class);

        return match ($request->get('action')) {
            'list_folders' => ['folders' => $library->folders($brand)],
            'upload' => app(ResourceUploads::class)->start($user, $brand, $request->validate((new ResourceUploadRequest)->rules()), false),
            default => $library->change($user, $brand, $request->validate(ResourceActionRequest::actionRules())),
        };
    }
}
