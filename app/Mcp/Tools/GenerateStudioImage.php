<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\MediaAsset;
use App\Models\Studio\StudioAiJob;
use App\Models\User;
use App\Services\Studio\StudioAi;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('generate_studio_image')]
#[Description('Genera, edita, amplía o varía imágenes de marca. status indica operaciones y cuota de los proveedores configurados. start encola un trabajo que consume cuota. Consulta get hasta ready y usa los UUID de output_assets. Requiere designs:ai.')]
class GenerateStudioImage extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::DESIGNS_AI;
    }

    protected function resource(): ?string
    {
        return 'brand';
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->brandSchema($schema) + [
            'action' => $schema->string()->enum(['status', 'start', 'get'])->required(),
            'kind' => $schema->string()->enum(StudioAi::KINDS)->description('Obligatorio para start'),
            'provider' => $schema->string()->enum(['openai', 'google'])->description('Obligatorio para start; debe estar configurado'),
            'prompt' => $schema->string()->description('Descripcion (obligatoria en generate y edit)'),
            'aspect' => $schema->string()->enum(StudioAi::ASPECTS)->description('Proporcion; en outpaint, la de destino'),
            'style' => $schema->string()->enum(array_keys(StudioAi::STYLES)),
            'count' => $schema->integer()->min(1)->max(3)->description('Variantes (1-3)'),
            'media_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del recurso multimedia. Imagen de esta marca (edit, outpaint, variation)'),
            'mask' => $schema->object()->description('Zona a editar {x,y,width,height} en fracciones 0-1 de la imagen'),
            'idempotency_key' => $schema->string()->description('8-64 caracteres [A-Za-z0-9_-]; repetir la peticion devuelve el mismo trabajo'),
            'job_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del trabajo. Trabajo de esta marca, obligatorio para get'),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $request->validate(['action' => ['required', 'in:status,start,get'], 'job_id' => ['required_if:action,get', 'nullable', PublicId::FORMAT]]);
        $brand = $this->brandFrom($request, $user);
        $ai = app(StudioAi::class);
        $action = (string) $request->get('action');
        if ($action === 'status') {
            return $ai->status($user);
        }
        if ($action === 'get') {
            return ['job' => $ai->present($user, $brand, PublicId::query(StudioAiJob::ownedBy($user->id)->where('brand_id', $brand->id), $request->get('job_id'), 'job_id')->firstOrFail(), true)];
        }
        $data = array_filter($request->only(['kind', 'provider', 'prompt', 'aspect', 'style', 'count', 'media_id', 'mask', 'idempotency_key']), fn ($v) => $v !== null);

        return ['job' => $ai->present($user, $brand, $ai->create($user, $brand, PublicId::resolveFields($data, MediaAsset::ownedBy($user->id), ['media_id'])), true)];
    }
}
