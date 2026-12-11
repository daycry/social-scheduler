<?php

namespace App\Mcp\Tools;

use App\Http\Requests\ListMediaRequest;
use App\Mcp\Abilities;
use App\Models\User;
use App\Services\Studio\StudioEditor;
use App\Services\Studio\StudioSharedFiles;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_design')]
#[Description('Devuelve el documento v1/v2 completo con su revisión, kit, recursos referenciados e historial de exportaciones. Con view=resources, el propietario o editor obtiene una página de la carpeta. Continúa con next_cursor como cursor. Usa la revisión al editar. file_url de recursos requiere Bearer. download_url de una exportación lista caduca. Requiere designs:read.')]
#[IsReadOnly]
class GetDesign extends SchedulerTool
{
    use SharedDesign;

    protected function ability(): string
    {
        return Abilities::DESIGNS_READ;
    }

    protected function resource(): ?string
    {
        return 'design';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'design_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del diseño')->required(),
            'view' => $schema->string()->enum(['design', 'resources'])->description('Documento por defecto o página de Recursos bajo demanda'),
            'exports_page' => $schema->integer()->min(1)->description('Página del historial, 50 exportaciones por página'),
            'folder_id' => $schema->string()->format(PublicId::FORMAT)->description('Carpeta de Recursos, raíz si se omite'),
            'kind' => $schema->string()->enum(['image', 'video', 'audio']),
            'sort' => $schema->string()->enum(['recent', 'name']),
            'date_from' => $schema->string()->format('date')->description('Fecha inicial incluida en la zona de la marca (UTC sin marca)'),
            'date_to' => $schema->string()->format('date')->description('Fecha final incluida en la zona de la marca (UTC sin marca)'),
            'min_size' => $schema->integer()->min(0)->description('Tamaño mínimo en bytes'),
            'max_size' => $schema->integer()->min(0)->description('Tamaño máximo en bytes'),
            'unused' => $schema->boolean()->description('Sin usos en publicaciones, series, autolistas, diseños o historial, kits y exportaciones protegidas'),
            'origin' => $schema->string()->enum(['export']),
            'search' => $schema->string()->description('Nombre de archivo'),
            'limit' => $schema->integer()->min(1)->max(100),
            'cursor' => $schema->string()->description('next_cursor de la página anterior'),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['design_id' => ['required', PublicId::FORMAT], 'view' => ['sometimes', 'in:design,resources'],
            'exports_page' => ['nullable', 'integer', 'min:1']] + array_intersect_key(ListMediaRequest::queryRules(), array_flip(['folder_id', 'search', 'sort', 'date_from', 'date_to', 'min_size', 'max_size', 'origin', 'unused', 'limit', 'cursor'])) + ['kind' => ['nullable', 'in:image,video,audio']]);
        $design = $this->accessibleDesign($user, $data['design_id']);
        $this->attributeBrand($design->brand_id);

        if (($data['view'] ?? 'design') === 'resources') {
            return app(StudioSharedFiles::class)->page($user, $design, $data, api: true);
        }

        return app(StudioEditor::class)->api($user, $design, (int) ($data['exports_page'] ?? 1));
    }
}
