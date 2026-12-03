<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\User;
use App\Services\Studio\StudioService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create_design')]
#[Description('Crea diseño nativo en una marca y snapshot revisión 1. Mismas validaciones del editor; no publica. Para recursos usa IDs propios list_media, registrados en la marca mediante API design-assets. Formato: rect usa radius (no rx, cornerRadius ni borderRadius); shadow es {color, blur, offsetX, offsetY} o lista de 1-4 apiladas (color #rrggbbaa; resplandor neón = varias sin desplazamiento); fill y background: hex, {type: linear, angle, stops} o {type: radial, cx, cy 0-1 de la caja, r 0.01-2 del lado mayor, stops}, stops [{offset 0-1, color}]; Texto con fontWeight entero de 100-900, en pasos de 100 (400 por defecto). font_id de manage_studio_font fija el archivo. Sin ID, fontFamily y fontWeight eligen el peso privado más cercano de la marca. Requiere designs:write.')]
class CreateDesign extends SchedulerTool
{
    use StudioPayload;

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
        return $this->brandSchema($schema) + $this->designPayloadSchema($schema);
    }

    protected function run(Request $request, User $user): array
    {
        $studio = app(StudioService::class);

        return $studio->present($user, $studio->create($user, $this->brandFrom($request, $user), $request->all()), true);
    }
}
