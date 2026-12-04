<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\User;
use App\Services\Studio\StudioFontLibrary;
use App\Services\Studio\StudioService;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('update_design')]
#[Description('Guarda el documento completo con la revisión de get_design. Ante un 409, recarga y concilia los cambios. En v2 conserva timeline, transiciones y propiedades de clips. Revisa la página con preview_design. Requiere designs:write.')]
class UpdateDesign extends SchedulerTool
{
    use SharedDesign, StudioPayload;

    public function description(): string
    {
        return parent::description().$this->studioDocumentDescription().app(StudioFontLibrary::class)->description();
    }

    protected function ability(): string
    {
        return Abilities::DESIGNS_WRITE;
    }

    protected function resource(): ?string
    {
        return 'design';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['design_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del diseño')->required(), 'revision' => $schema->integer()->min(1)->required(),
            'kit_revision' => $schema->integer()->min(1)->description('Opcional: restaurar la referencia del kit de una revisión existente del mismo diseño al deshacer, junto al documento')] + $this->designPayloadSchema($schema);
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['design_id' => ['required', PublicId::FORMAT], 'folder_id' => ['nullable', PublicId::FORMAT]]);
        $studio = app(StudioService::class);

        return $studio->present($user, $studio->update($user, $this->accessibleDesign($user, $data['design_id']), $request->except(['folder_id'])), true);
    }
}
