<?php

namespace App\Mcp\Tools;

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
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('manage_resources')]
#[Description('Organiza los Recursos de una marca propia. uses requiere resources:uses y devuelve el total y los primeros 50 usos visibles por tipo y UUID (nombres de hasta 120 caracteres), incluidos diseños archivados o historial, series, autolistas y exportaciones protegidas. batch requiere resources:batch y devuelve un resultado por UUID en orden. unlink quita el vínculo de esta marca, delete borra el original sujeto a las protecciones globales (con scope=unclassified, el de un archivo sin clasificar), attach añade archivos propios a la marca brand_id, en la carpeta parent_id, aunque ya estén en otra marca (el archivo sigue siendo uno) y compose prepara el borrador de imágenes y vídeos. list_folders devuelve el árbol. parent_id es el destino (null para raíz). upload reserva cuota y devuelve un ticket: transfiere los bytes, completa si procede y ejecuta attach con los datos devueltos. Una reserva vacía caduca por defecto a las 3 horas (MEDIA_RESERVATION_TTL_HOURS). El valor predeterminado deja al menos una hora de margen tras la vigencia de la URL de subida. El PUT local reinicia ese plazo al empezar. Las subidas con bytes transferidos siguen el plazo de limpieza de pendientes. Reintenta attach con el mismo UUID. El transporte REST requiere media:write. Al renombrar, el nombre cambia en todas las marcas y publicaciones que usan este archivo.')]
class ManageResources extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::RESOURCES_WRITE;
    }

    protected function abilityFor(Request $request): string
    {
        return match ($request->get('action')) {
            'uses' => Abilities::RESOURCES_USES,
            'batch' => Abilities::RESOURCES_BATCH,
            'list_folders' => Abilities::MEDIA_READ,
            'upload' => Abilities::RESOURCES_UPLOAD,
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
            'action' => $schema->string()->enum([...ResourceLibrary::ACTIONS, 'list_folders', 'upload', 'uses', 'batch'])->required(),
            'scope' => $schema->string()->enum(['folder', 'unclassified'])->description('Ámbito de la consulta de usos y del borrado en lote'),
            'operation' => $schema->string()->enum(ResourceBatchRequest::OPERATIONS),
            'media_ids' => $schema->array()->items($schema->string()->format('uuid'))->description('Hasta 50 archivos en orden. Hasta 30 lotes por minuto por solicitante entre move, attach, unlink y delete. Compose queda fuera de ese cupo.'),
            'folder_id' => $schema->string()->format('uuid'),
            'parent_id' => $schema->string()->format('uuid')->nullable(),
            'media_id' => $schema->string()->format('uuid'),
            'name' => $schema->string(),
            'mime' => $schema->string(),
            'size' => $schema->integer(),
            'confirmed' => $schema->boolean(),
        ];
    }

    private function uses(Request $request, User $user, Brand $brand): array
    {
        $data = $request->validate(['media_id' => ['required', 'uuid']] + (new ResourceUsesRequest)->rules());

        return app(ResourceUsage::class)->detail($user, $brand, $data['media_id'], $data['scope'] ?? 'folder');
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
