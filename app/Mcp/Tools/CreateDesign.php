<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\User;
use App\Services\Studio\StudioFontLibrary;
use App\Services\Studio\StudioPresets;
use App\Services\Studio\StudioService;
use App\Services\Studio\StudioTemplates;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create_design')]
#[Description('Crea diseño nativo en una marca y snapshot revisión 1. Mismas validaciones del editor; no publica. Para recursos usa IDs propios list_media, registrados en la marca mediante API design-assets. Formato: rect usa radius (no rx, cornerRadius ni borderRadius); shadow es {color, blur, offsetX, offsetY} o lista de 1-4 apiladas (color #rrggbbaa; resplandor neón = varias sin desplazamiento); fill y background: hex, {type: linear, angle, stops} o {type: radial, cx, cy 0-1 de la caja, r 0.01-2 del lado mayor, stops}, stops [{offset 0-1, color}]; Texto con fontWeight entero de 100-900, en pasos de 100 (400 por defecto). font_id de manage_studio_font fija el archivo. Sin ID, fontFamily y fontWeight eligen el peso privado más cercano de la marca. Requiere designs:write.')]
class CreateDesign extends SchedulerTool
{
    use StudioPayload;

    public function description(): string
    {
        $formats = array_map(fn (array $preset) => "{$preset['key']} ({$preset['w']}×{$preset['h']})", app(StudioPresets::class)->all());
        $templates = array_map(fn (array $template) => "{$template['key']} ({$template['name']})", app(StudioTemplates::class)->all());

        return parent::description().$this->studioGeometryDescription().' Usa template con name para crear desde una plantilla de sistema con el kit de la marca. Las claves disponibles son '.implode(', ', $templates).'. Al enviar document, elige preset o indica document.width y document.height. Con preset puedes omitir ambas dimensiones; las dimensiones explícitas deben coincidir. Formatos: '.implode(', ', $formats).'.'.app(StudioFontLibrary::class)->description();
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
        return $this->brandSchema($schema) + [
            'preset' => $schema->string()->enum(array_column(app(StudioPresets::class)->all(), 'key'))
                ->description('Formato del lienzo. Completa las dimensiones omitidas del documento; las dimensiones explícitas deben coincidir.'),
            'template' => $schema->string()->enum(app(StudioTemplates::class)->keys())
                ->description('Clave de plantilla de sistema. Se utiliza sin document ni preset.'),
        ] + $this->designPayloadSchema($schema, dimensionsRequired: false, documentRequired: false);
    }

    protected function run(Request $request, User $user): array
    {
        $studio = app(StudioService::class);
        $brand = $this->brandFrom($request, $user);
        $data = $request->all();
        if (array_key_exists('template', $data)) {
            if (array_key_exists('document', $data) || array_key_exists('preset', $data)) {
                throw ValidationException::withMessages(['template' => 'Envía template sin document ni preset.']);
            }
            $data['document'] = app(StudioTemplates::class)->document($user, $brand, $data['template']);
        } elseif (array_key_exists('preset', $data)) {
            $formats = app(StudioPresets::class)->all();
            $preset = Arr::first($formats, fn (array $format) => $format['key'] === $data['preset']);
            if ($preset === null) {
                throw ValidationException::withMessages(['preset' => 'Claves válidas: '.implode(', ', array_column($formats, 'key')).'.']);
            }
            if (is_array($data['document'] ?? null)) {
                foreach (['width' => $preset['w'], 'height' => $preset['h']] as $field => $size) {
                    if (array_key_exists($field, $data['document']) && $data['document'][$field] !== $size) {
                        throw ValidationException::withMessages(['document.'.$field => "La dimensión debe ser $size para el preset {$preset['key']}."]);
                    }
                    $data['document'][$field] = $size;
                }
            }
        }

        return $studio->present($user, $studio->create($user, $brand, $data), true);
    }
}
