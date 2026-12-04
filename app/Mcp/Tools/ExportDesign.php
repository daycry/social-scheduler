<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\Studio\Design;
use App\Models\User;
use App\Services\Studio\StudioExports;
use App\Services\Studio\StudioFrames;
use App\Services\Studio\StudioRenderer;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('export_design')]
#[Description('Encola el render de la revisión guardada en el orden de pages. MP4 incluye audio y GIF es silencioso. Ambos requieren transparencia desactivada y frame_times vacío u omitido. Consulta el trabajo con manage_design_export. Requiere designs:write.')]
class ExportDesign extends SchedulerTool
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
        return ['design_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del diseño')->required(), 'revision' => $schema->integer()->min(1)->required(),
            'format' => $schema->string()->enum(['png', 'jpeg', 'webp', 'svg', 'pdf', 'pptx', 'mp4', 'gif'])->required(),
            'pages' => $schema->array()->items($schema->string())->required(), 'scale' => $schema->number()->min(0.1)->max(4),
            'frame_times' => $schema->array()->items($schema->object(['page_id' => $schema->string()->required(), 'time' => $schema->number()->min(0)->max(3600)->required()]))
                ->description('Fotogramas estáticos de v2. Usa segundos locales menores que la duración de cada página seleccionada y un valor por página. Por defecto, 0.'),
            'transparent' => $schema->boolean(), 'watermark' => $schema->boolean()->description('Marca de agua del kit (solo png, jpeg y webp): omitido usa la configuración de la marca, false la desactiva, true la fuerza.'), 'quality' => $schema->number()->min(0.1)->max(1)];
    }

    protected function run(Request $request, User $user): array
    {
        app(StudioFrames::class)->assertJsonList(request(), 'params.arguments.frame_times');
        $data = $request->validate(['design_id' => ['required', PublicId::FORMAT]]);
        $export = app(StudioRenderer::class)->export($user, $this->owned(Design::class, $user, $data['design_id'], 'design_id', 'Diseño', masculine: true), $request->all());

        return app(StudioExports::class)->present($user, $export);
    }
}
