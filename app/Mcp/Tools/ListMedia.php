<?php

namespace App\Mcp\Tools;

use App\Http\Requests\ListMediaRequest;
use App\Mcp\Abilities;
use App\Models\User;
use App\Services\MediaListing;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_media')]
#[Description('Lista recursos de tu biblioteca. Usa media en estado listo por UUID para adjuntarla o publicar. En importaciones pendientes, bytes y total muestran el progreso. En inválidas, error indica el motivo. Sigue next_cursor. Para descargar un archivo listo, usa download_media. Requiere media:read.')]
#[IsReadOnly]
class ListMedia extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::MEDIA_READ;
    }

    protected function resource(): ?string
    {
        return 'media';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'brand_id' => $schema->string()->format('uuid')->description('Marca propietaria de la biblioteca'),
            'folder_id' => $schema->string()->format('uuid')->description('Carpeta a la que se limitan la búsqueda y los filtros. Sin ella se lista la raíz, y con una búsqueda o un filtro, toda la marca'),
            'scope' => $schema->string()->enum(['folder', 'unclassified', 'picker', 'studio']),
            'sort' => $schema->string()->enum(['recent', 'name']),
            'date_from' => $schema->string()->format('date')->description('Fecha inicial incluida en la zona de la marca (UTC sin marca)'),
            'date_to' => $schema->string()->format('date')->description('Fecha final incluida en la zona de la marca (UTC sin marca)'),
            'min_size' => $schema->integer()->min(0)->description('Tamaño mínimo en bytes'),
            'max_size' => $schema->integer()->min(0)->description('Tamaño máximo en bytes'),
            'unused' => $schema->boolean()->description('Sin usos en publicaciones, series, autolistas, plantillas, SmartLinks, sitios, imagen de marca, diseños o historial, kits y exportaciones protegidas'),
            'origin' => $schema->string()->enum(['export']),
            'search' => $schema->string(),
            'status' => $schema->string()->enum(['listo', 'pendiente', 'invalido', 'todos'])->description('Estado a listar (por defecto listo). pendiente = importaciones en curso con su progreso; invalido = fallidas con su motivo'),
            'kind' => $schema->string()->enum(MediaListing::KINDS)->description('Con marca se incluyen imágenes, vídeos, audios y PDF. El selector solo ofrece imágenes y vídeos.'),
            'limit' => $schema->integer()->description('Cuantas devolver (1-100, por defecto 50)'),
            'cursor' => $schema->string()->description('Cursor opaco: el next_cursor de la página anterior'),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $filters = $request->validate(ListMediaRequest::queryRules());

        return app(MediaListing::class)->page($user, $request->get('status'), $request->get('limit'), $request->get('cursor'), kind: $request->get('kind'), filters: $filters);
    }
}
