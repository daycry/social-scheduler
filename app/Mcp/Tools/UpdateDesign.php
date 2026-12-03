<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\User;
use App\Services\Studio\StudioFontLibrary;
use App\Services\Studio\StudioService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('update_design')]
#[Description('Guarda nueva revisión del diseño. revision debe coincidir con la versión actual de get_design; 409 exige recargar y resolver cambios antes de reintentar. Conserva propiedades del documento. No publica. Formato: rect usa radius (no rx, cornerRadius ni borderRadius); shadow es {color, blur, offsetX, offsetY} o lista de 1-4 apiladas (color #rrggbbaa; resplandor neón = varias sin desplazamiento); fill y background: hex, {type: linear, angle, stops} o {type: radial, cx, cy 0-1 de la caja, r 0.01-2 del lado mayor, stops}, stops [{offset 0-1, color}]; Texto con fontWeight entero de 100-900, en pasos de 100 (400 por defecto). font_id de manage_studio_font fija el archivo. Sin ID, fontFamily y fontWeight eligen el peso privado más cercano de la marca. Requiere designs:write.')]
class UpdateDesign extends SchedulerTool
{
    use SharedDesign, StudioPayload;

    public function description(): string
    {
        return parent::description().$this->studioGeometryDescription().app(StudioFontLibrary::class)->description();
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
        return ['design_id' => $schema->integer()->required(), 'revision' => $schema->integer()->min(1)->required(),
            'kit_revision' => $schema->integer()->min(1)->description('Opcional: restaurar la referencia del kit de una revisión existente del mismo diseño al deshacer, junto al documento')] + $this->designPayloadSchema($schema);
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['design_id' => ['required', 'integer', 'min:1']]);
        $studio = app(StudioService::class);

        return $studio->present($user, $studio->update($user, $this->accessibleDesign($user, $data['design_id']), $request->all()), true);
    }
}
