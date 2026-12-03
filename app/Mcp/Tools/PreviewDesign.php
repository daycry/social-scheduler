<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\Brand;
use App\Models\Studio\DesignExport;
use App\Models\User;
use App\Services\Studio\StudioCollab;
use App\Services\Studio\StudioPreview;
use App\Services\Studio\StudioRenderFailure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('preview_design')]
#[Description('Devuelve una imagen MCP de un diseño accesible o una exportación propia. Indica exactamente uno de design_id (page_id opcional, primera página por defecto; revision opcional, actual por defecto) o export_id (exportación ready; primera imagen de PNG/JPEG/WebP o un fotograma de MP4/GIF en at_ms, por defecto 0). max_side limita el lado mayor a 1024 px por defecto, con tope de 2048. Si sigue en cola, repite la llamada con los mismos parámetros. Requiere designs:read.')]
#[IsReadOnly]
class PreviewDesign extends SchedulerTool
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
            'design_id' => $schema->integer()->min(1)->description('ID del diseño propio o compartido. Alternativa a export_id.'),
            'page_id' => $schema->string()->max(64)->description('ID de una página del documento. Por defecto, la primera. Solo con design_id.'),
            'revision' => $schema->integer()->min(1)->description('Revisión guardada del diseño. Por defecto, la actual. Solo con design_id.'),
            'export_id' => $schema->integer()->min(1)->description('ID de una exportación propia en estado ready. Alternativa a design_id.'),
            'at_ms' => $schema->integer()->min(0)->description('Instante en milisegundos desde el inicio. Solo para exportaciones MP4/GIF, con valor 0 por defecto.'),
            'max_side' => $schema->integer()->min(1)->max(StudioPreview::MAX_SIDE)->default(StudioPreview::DEFAULT_SIDE)->description('Límite en píxeles para el lado mayor.'),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        if ($request->has('design_id') === $request->has('export_id')) {
            throw new InvalidArgumentException('Indica exactamente uno de design_id o export_id.');
        }

        $data = $request->validate([
            'design_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'page_id' => ['missing_with:export_id', 'sometimes', 'required', 'string', 'max:64'],
            'revision' => ['missing_with:export_id', 'sometimes', 'required', 'integer', 'min:1'],
            'export_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'at_ms' => ['missing_with:design_id', 'sometimes', 'required', 'integer', 'min:0'],
            'max_side' => ['sometimes', 'required', 'integer', 'min:1', 'max:'.StudioPreview::MAX_SIDE],
        ]);
        $maxSide = (int) ($data['max_side'] ?? StudioPreview::DEFAULT_SIDE);
        $preview = app(StudioPreview::class);

        try {
            if (isset($data['export_id'])) {
                $export = $this->owned(DesignExport::class, $user, $data['export_id'], 'Exportación');
                $this->owned(Brand::class, $user, $export->brand_id, 'Marca');

                return $preview->export($user, $export, isset($data['at_ms']) ? (int) $data['at_ms'] : null, $maxSide);
            }

            $design = $this->accessibleDesign($user, $data['design_id']);
            $collab = app(StudioCollab::class);
            $owner = $collab->authorize($user, $design, 'view');
            $this->owned(Brand::class, $owner, $design->brand_id, 'Marca');

            $result = $preview->page($user, $design, $data['page_id'] ?? null, isset($data['revision']) ? (int) $data['revision'] : null, $maxSide);
            $collab->authorize($user, $design, 'view');

            return $result;
        } catch (StudioRenderFailure $e) {
            throw new InvalidArgumentException($e->getMessage(), previous: $e);
        }
    }

    protected function resultResponse(array $result): Response
    {
        return Response::image($result['data'], $result['mime']);
    }
}
