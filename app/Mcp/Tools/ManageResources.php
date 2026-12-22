<?php

namespace App\Mcp\Tools;

use App\Enums\Audience;
use App\Http\Requests\ResourceActionRequest;
use App\Http\Requests\ResourceBatchRequest;
use App\Http\Requests\ResourceUploadRequest;
use App\Http\Requests\ResourceUsesRequest;
use App\Mcp\Abilities;
use App\Models\Brand;
use App\Models\User;
use App\Services\Media\ResourceBatch;
use App\Services\Media\ResourceLibrary;
use App\Services\Media\ResourceUploads;
use App\Services\Media\ResourceUsage;
use App\Services\MediaUploadService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('manage_resources')]
#[Description('Organiza los Recursos de una marca propia. Usa list_folders para ver carpetas, uses para consultar usos y batch para operar sobre varios archivos. upload reserva espacio y devuelve enlaces temporales que cualquiera que los tenga puede usar. Envía los bytes con el ticket y usa complete en R2/S3. Ambas acciones requieren resources:upload y media:write. Termina con attach para añadir el archivo listo a la marca. parent_id es la carpeta de destino o null para la raíz. unlink quita el vínculo de la marca y delete borra el original si está libre.')]
class ManageResources extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::RESOURCES_WRITE;
    }

    protected function abilityFor(Request $request): string|array
    {
        return match ($request->get('action')) {
            'uses' => Abilities::RESOURCES_USES,
            'batch' => Abilities::RESOURCES_BATCH,
            'list_folders' => Abilities::MEDIA_READ,
            'upload', 'complete' => [Abilities::RESOURCES_UPLOAD, Abilities::MEDIA_WRITE],
            default => $this->ability(),
        };
    }

    protected function resource(): string
    {
        return 'resource';
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->brandSchema($schema) + [
            'action' => $schema->string()->enum([...ResourceLibrary::ACTIONS, 'list_folders', 'upload', 'complete', 'uses', 'batch'])->required(),
            'scope' => $schema->string()->enum(['folder', 'unclassified'])->description('Ámbito de la consulta de usos y del borrado en lote'),
            'operation' => $schema->string()->enum(ResourceBatchRequest::OPERATIONS),
            'media_ids' => $schema->array()->items($schema->string()->format('uuid'))->description('Hasta 50 archivos en orden. Hasta 30 lotes por minuto por solicitante entre move, attach, unlink y delete. Compose queda fuera de ese cupo.'),
            'folder_id' => $schema->string()->format('uuid'),
            'parent_id' => $schema->string()->format('uuid')->nullable(),
            'media_id' => $schema->string()->format('uuid'),
            'name' => $schema->string(),
            'mime' => $schema->string(),
            'size' => $schema->integer(),
            'parts' => $schema->array()->items($schema->object([
                'number' => $schema->integer()->min(1)->max(10000)->required(),
                'etag' => $schema->string()->max(200)->required(),
            ]))->max(10000)->description('Para complete en modo multipart, número y ETag de cada parte subida.'),
            'confirmed' => $schema->boolean(),
        ];
    }

    private function uses(Request $request, User $user, Brand $brand): array
    {
        $data = $request->validate(['media_id' => ['required', 'uuid']] + (new ResourceUsesRequest)->rules());

        return app(ResourceUsage::class)->detail($user, $brand, $data['media_id'], $data['scope'] ?? 'folder', Audience::External);
    }

    private function batch(Request $request, User $user, Brand $brand): array
    {
        if (is_array($request->get('media_ids'))) {
            $request->merge(['media_ids' => ResourceBatchRequest::normalizeIds($request->get('media_ids'))]);
        }
        $data = $request->validate((new ResourceBatchRequest)->rules(), ['media_ids.max' => '422: El lote admite hasta 50 archivos.']);

        return app(ResourceBatch::class)->run($user, $brand, $data, 'mcp');
    }

    protected function resultResponse(array $result): Response
    {
        if (isset($result['results']) && ResourceBatch::status($result) !== 200) {
            return Response::error(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }

        return parent::resultResponse($result);
    }

    protected function run(Request $request, User $user): array
    {
        if ($request->get('action') === 'complete') {
            $data = $request->validate(['media_id' => ['required', 'uuid']] + MediaUploadService::COMPLETE_RULES);

            return app(ResourceUploads::class)->complete($user, $data['media_id'], $data['parts'] ?? []);
        }

        try {
            $brand = $this->brandFrom($request, $user);
        } catch (NotOwned) {
            abort(404);
        }
        $library = app(ResourceLibrary::class);

        return match ($request->get('action')) {
            'uses' => $this->uses($request, $user, $brand),
            'batch' => $this->batch($request, $user, $brand),
            'list_folders' => ['folders' => $library->folders($brand)],
            'upload' => app(ResourceUploads::class)->start($user, $brand, $request->validate((new ResourceUploadRequest)->rules()), false),
            default => $library->change($user, $brand, $request->validate(ResourceActionRequest::actionRules())),
        };
    }
}
