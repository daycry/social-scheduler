<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\Studio\DesignFolder;
use App\Models\User;
use App\Services\Studio\StudioService;
use App\Support\CursorPage;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_designs')]
#[Description('Lista resúmenes de diseños de una marca. Usa get_design para obtener el documento. query hace búsqueda literal. Envía next_cursor como cursor para continuar. Requiere designs:read.')]
#[IsReadOnly]
class ListDesigns extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::DESIGNS_READ;
    }

    protected function resource(): ?string
    {
        return 'brand';
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->brandSchema($schema) + ['query' => $schema->string(), 'folder_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la carpeta'), 'templates' => $schema->boolean(),
            'archived' => $schema->boolean(), 'limit' => $schema->integer()->min(1)->max(100)->description('Cuantos devolver (1-100, por defecto 24)'),
            'cursor' => $schema->string()->description('Cursor opaco: el next_cursor de la pagina anterior')];
    }

    protected function run(Request $request, User $user): array
    {
        $filters = $request->validate(['query' => ['nullable', 'string', 'max:120'], 'folder_id' => ['nullable', PublicId::FORMAT],
            'templates' => ['nullable', 'boolean'], 'archived' => ['nullable', 'boolean']] + CursorPage::RULES);

        $brand = $this->brandFrom($request, $user);
        $filters = PublicId::resolveFields($filters, DesignFolder::ownedBy($user->id)->where('brand_id', $brand->id), ['folder_id']);

        return app(StudioService::class)->designs($user, $brand, $filters);
    }
}
