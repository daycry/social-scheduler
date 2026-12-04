<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\Brand;
use App\Models\Studio\StudioDataset;
use App\Models\User;
use App\Services\Studio\StudioDatasetActions;
use App\Services\Studio\StudioDatasetInput;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('manage_studio_dataset')]
#[Description('Gestiona datasets privados y versionados. replace/import de un recurso usan la revisión actual. rows pagina hasta 100 registros o 6 MiB con revisión fija. import recibe CSV/TSV hasta 25 MB o JSON tipado hasta 52 MB si cabe en el transporte. Para archivos grandes usa el multipart de la API. export devuelve un enlace privado para Bearer designs:read. list/get/rows/history/export requieren designs:read y los cambios designs:write.')]
final class ManageStudioDataset extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::DESIGNS_WRITE;
    }

    protected function abilityFor(Request $request): string
    {
        return in_array($request->get('action'), ['list', 'get', 'rows', 'history', 'export'], true) ? Abilities::DESIGNS_READ : Abilities::DESIGNS_WRITE;
    }

    protected function resource(): ?string
    {
        return 'studio_dataset';
    }

    protected function resultResponse(array $result): Response
    {
        return Response::text(json_encode($result, StudioDatasetInput::JSON_FLAGS));
    }

    public function toArray(): array
    {
        $tool = parent::toArray();
        $tool['inputSchema']['additionalProperties'] = false;

        return $tool;
    }

    public function schema(JsonSchema $schema): array
    {
        $id = fn () => $schema->string()->min(1)->max(64)->pattern('^[A-Za-z0-9_-]+$');

        return [
            'action' => $schema->string()->enum(['list', 'get', 'create', 'replace', 'rows', 'history', 'import', 'export', 'archive', 'restore'])->required(),
            'brand_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la marca')->required(), 'dataset_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del dataset'),
            'name' => $schema->string()->min(1)->max(255), 'revision' => $schema->integer()->min(1),
            'query' => $schema->string()->max(120), 'page' => $schema->integer()->min(1), 'per_page' => $schema->integer()->min(1)->max(100),
            'offset' => $schema->integer()->min(0)->max(1000), 'limit' => $schema->integer()->min(1)->max(100),
            'format' => $schema->string()->enum(['csv', 'tsv', 'json']), 'mode' => $schema->string()->enum(['spreadsheet', 'text']), 'header' => $schema->boolean(),
            'text' => $schema->string()->max(52000000),
            'table' => $schema->object([
                'columns' => $schema->array()->min(1)->max(100)->items($schema->object(['id' => $id()->required(), 'label' => $schema->string()->max(500)->required()])->withoutAdditionalProperties())->required(),
                'rows' => $schema->array()->max(1000)->items($schema->object(['id' => $id()->required(), 'values' => $schema->array()->max(100)->items($schema->anyOf([$schema->string()->max(10000)->nullable(), $schema->number()]))->required()])->withoutAdditionalProperties())->required(),
            ])->withoutAdditionalProperties(),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $input = $request->all();
        // The MCP SDK uses associative decoding. Re-read typed table arguments as
        // objects from the already bounded HTTP body so {} cannot become [].
        if (array_key_exists('table', $input) && request()->is('mcp')) {
            $envelope = StudioDatasetInput::objectJson(request()->getContent(), 'body');
            $params = $envelope['params'] ?? null;
            if ($params instanceof \stdClass && ($params->name ?? null) === 'manage_studio_dataset' && ($params->arguments ?? null) instanceof \stdClass) {
                $input = get_object_vars($params->arguments);
            }
        }
        $action = StudioDatasetInput::text($input, 'action', 7);
        if (! in_array($action, ['list', 'get', 'create', 'replace', 'rows', 'history', 'import', 'export', 'archive', 'restore'], true)) {
            StudioDatasetInput::fail('action', 'Unsupported dataset action.');
        }
        $brandId = PublicId::query(Brand::ownedBy($user->id), $input['brand_id'] ?? null, 'brand_id')->firstOrFail()->id;
        $datasetId = in_array($action, ['list', 'create'], true) || ($action === 'import' && ! array_key_exists('dataset_id', $input)) ? null : PublicId::query(StudioDataset::ownedBy($user->id)->where('brand_id', $brandId), $input['dataset_id'] ?? null, 'dataset_id')->firstOrFail()->id;
        if ($datasetId === null && array_key_exists('dataset_id', $input)) {
            StudioDatasetInput::fail('dataset_id', 'Not accepted for this action.');
        }
        unset($input['action'], $input['brand_id'], $input['dataset_id']);
        if (array_key_exists('file', $input)) {
            StudioDatasetInput::fail('file', 'MCP import accepts text; use multipart API for files.');
        }

        return app(StudioDatasetActions::class)->execute($user->id, $brandId, $action, $datasetId, $input);
    }
}
