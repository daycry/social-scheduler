<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\Studio\DesignFolder;
use App\Models\User;
use App\Services\Studio\StudioFontLibrary;
use App\Services\Studio\StudioPresets;
use App\Services\Studio\StudioService;
use App\Services\Studio\StudioTemplates;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create_design')]
#[Description('Crea un diseño en revisión 1. Usa attach_design_asset para registrar recursos y preview_design para revisar la composición. Requiere designs:write.')]
class CreateDesign extends SchedulerTool
{
    use StudioPayload;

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
        $presets = app(StudioPresets::class)->all();
        $templates = app(StudioTemplates::class)->all();
        $formats = array_map(fn (array $preset) => "{$preset['key']} ({$preset['w']}×{$preset['h']})", $presets);
        $names = array_map(fn (array $template) => "{$template['key']} ({$template['name']})", $templates);

        return $this->brandSchema($schema) + [
            'preset' => $schema->string()->enum(array_column($presets, 'key'))
                ->description('Completa las dimensiones omitidas de document. Las explícitas deben coincidir. Sin preset, document requiere ambas. '.implode(', ', $formats).'.'),
            'template' => $schema->string()->enum(array_column($templates, 'key'))
                ->description('Crea desde una plantilla de sistema con el kit de marca. Usa template sin document ni preset. '.implode(', ', $names).'.'),
        ] + $this->designPayloadSchema($schema, dimensionsRequired: false, documentRequired: false);
    }

    protected function run(Request $request, User $user): array
    {
        $studio = app(StudioService::class);
        $brand = $this->brandFrom($request, $user);
        $data = PublicId::resolveFields($request->all(), DesignFolder::ownedBy($user->id)->where('brand_id', $brand->id), ['folder_id']);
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
