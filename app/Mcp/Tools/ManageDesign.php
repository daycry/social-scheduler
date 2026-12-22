<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\Studio\Design;
use App\Models\User;
use App\Services\Studio\StudioAutomation;
use App\Services\Studio\StudioDesignRemoval;
use App\Services\Studio\StudioService;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('manage_design')]
#[Description('Gestiona un diseño propio. duplicate crea una copia independiente. archive/restore conservan revisiones y exportaciones. delete_forever elimina para siempre un diseño de la papelera, con sus revisiones, comentarios, enlaces, accesos (también los de las copias que hicieron sus invitados), miniatura y descargas; cancela sus exportaciones en curso y conserva los archivos de Recursos y las publicaciones. Es IRREVERSIBLE: exige confirm: true y la confirmación humana explícita antes de llamarla; sin confirm no borra nada. template guarda una copia como plantilla, instantiate rellena sus campos y untemplate hace que una plantilla vuelva a ser un diseño, sin crear revisión. resize adapta el lienzo y apply-kit aplica la identidad de marca. variants crea hasta 12 copias en una transacción. Las operaciones de plantilla, tamaño, kit y variantes devuelven {design} o {designs}; si aplican el kit añaden kit {changed, kept_fonts}. Requiere designs:write.')]
class ManageDesign extends SchedulerTool
{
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
        return ['action' => $schema->string()->enum(['duplicate', 'archive', 'restore', 'delete_forever', 'template', 'untemplate', 'instantiate', 'resize', 'variants', 'apply-kit'])->required(),
            'design_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del diseño')->required(), 'name' => $schema->string()->description('Nombre opcional para duplicate/template/instantiate'),
            'revision' => $schema->integer()->min(1)->description('Obligatoria salvo duplicate/archive/restore/delete_forever/untemplate'),
            'confirm' => $schema->boolean()->description('delete_forever: debe ser true; el borrado es irreversible'),
            'fields' => $schema->object()->description('Valores literales por cada clave de template_fields; valores vacíos/espacios preservados'),
            'apply_brand_kit' => $schema->boolean(), 'width' => $schema->integer()->min(40)->max(8000), 'height' => $schema->integer()->min(40)->max(8000),
            'mode' => $schema->string()->enum(['canvas', 'contain', 'cover']),
            'variants' => $schema->array()->items($schema->object(['name' => $schema->string(), 'width' => $schema->integer()->min(40)->max(8000)->required(),
                'height' => $schema->integer()->min(40)->max(8000)->required(), 'mode' => $schema->string()->enum(['canvas', 'contain', 'cover'])]))];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['action' => ['required', 'in:duplicate,archive,restore,delete_forever,template,untemplate,instantiate,resize,variants,apply-kit'], 'design_id' => ['required', PublicId::FORMAT], 'name' => ['nullable', 'string', 'max:255']]);
        if ($data['action'] === 'delete_forever' && $request->get('confirm') !== true) {
            throw new InvalidArgumentException('delete_forever elimina el diseño para siempre y no se puede deshacer: confirm debe ser true tras la confirmación humana. No se ha borrado nada.');
        }
        $design = in_array($data['action'], ['restore', 'delete_forever'], true)
            ? PublicId::query(Design::ownedBy($user->id)->withTrashed(), $data['design_id'], 'design_id')->firstOrFail()
            : $this->owned(Design::class, $user, $data['design_id'], 'design_id', 'Diseño', masculine: true);
        $studio = app(StudioService::class);
        if (in_array($data['action'], ['template', 'instantiate', 'resize', 'variants', 'apply-kit'], true)) {
            $payload = $request->all();
            unset($payload['action'], $payload['design_id']);

            return app(StudioAutomation::class)->perform($user, $design, $data['action'], $payload, true);
        }
        if ($data['action'] === 'archive') {
            $studio->archive($user, $design);

            return ['id' => $design->uuid, 'archived' => true];
        }

        if ($data['action'] === 'delete_forever') {
            app(StudioDesignRemoval::class)->forever($user, $design);

            return ['id' => $design->uuid, 'deleted' => true];
        }

        if ($data['action'] === 'untemplate') {
            return ['design' => $studio->present($user, $studio->releaseTemplate($user, $design), true)];
        }

        return $studio->present($user, $data['action'] === 'restore' ? $studio->restore($user, $design)
            : $studio->duplicate($user, $design, $data['name'] ?? null), true);
    }
}
