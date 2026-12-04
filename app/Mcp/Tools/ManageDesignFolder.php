<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\Studio\Design;
use App\Models\Studio\DesignFolder;
use App\Models\User;
use App\Services\Studio\StudioService;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('manage_design_folder')]
#[Description('Agrupa diseños de una marca. Usa folder_id al crear, filtrar o mover un diseño. Al eliminar una carpeta, sus diseños activos y archivados pasan a «Sin carpeta» y conservan sus revisiones. list requiere designs:read y los cambios designs:write.')]
class ManageDesignFolder extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::DESIGNS_WRITE;
    }

    protected function abilityFor(Request $request): string
    {
        return $request->get('action') === 'list' ? Abilities::DESIGNS_READ : Abilities::DESIGNS_WRITE;
    }

    protected function resource(): ?string
    {
        return 'brand';
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->brandSchema($schema) + ['action' => $schema->string()->enum(['list', 'create', 'rename', 'move', 'delete'])->required(),
            'name' => $schema->string()->description('Obligatorio para create, hasta 255 caracteres'),
            'folder_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la carpeta. Obligatorio para rename y delete; destino de move (vacio = Sin carpeta); debe pertenecer a esta marca'),
            'design_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del diseño. Obligatorio para move; debe ser un diseño propio de esta marca')];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['action' => ['required', 'in:list,create,rename,move,delete'],
            'name' => ['required_if:action,create,rename', 'nullable', 'string', 'max:255'],
            'folder_id' => ['required_if:action,rename,delete', 'nullable', PublicId::FORMAT],
            'design_id' => ['required_if:action,move', 'nullable', PublicId::FORMAT]]);
        $brand = $this->brandFrom($request, $user);
        $studio = app(StudioService::class);
        if ($data['action'] === 'list') {
            return ['folders' => $studio->folders($user, $brand)->toArray()];
        }
        if ($data['action'] === 'create') {
            return $studio->createFolder($user, $brand, $data['name'])->toArray();
        }
        if ($data['action'] === 'move') {
            $design = PublicId::query(Design::ownedBy($user->id)->where('brand_id', $brand->id), $data['design_id'], 'design_id')->firstOrFail();
            $folderId = PublicId::resolve(DesignFolder::ownedBy($user->id)->where('brand_id', $brand->id), $data['folder_id'] ?? null, 'folder_id');
            $moved = $studio->moveDesign($user, $design, $folderId);

            return ['design_id' => $moved->uuid, 'folder_id' => $data['folder_id'] ?? null];
        }
        $folder = PublicId::query(DesignFolder::ownedBy($user->id)->where('brand_id', $brand->id), $data['folder_id'], 'folder_id')->firstOrFail();
        if ($data['action'] === 'rename') {
            return $studio->renameFolder($user, $folder, $data['name'])->toArray();
        }

        return ['id' => $folder->uuid, 'deleted' => true, 'designs_moved' => $studio->deleteFolder($user, $folder)];
    }
}
