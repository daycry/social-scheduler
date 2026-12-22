<?php

namespace App\Mcp\Tools;

use App\Enums\Audience;
use App\Mcp\Abilities;
use App\Models\Studio\Design;
use App\Models\Studio\StudioBulkRun;
use App\Models\User;
use App\Services\Studio\Bulk\BulkInput;
use App\Services\Studio\Bulk\BulkRuns;
use App\Services\Studio\StudioWatermark;
use App\Support\CursorPage;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Sanctum\Exceptions\MissingAbilityException;

#[Name('batch_designs')]
#[Description('Crea un diseño por fila de una tabla a partir de un diseño o plantilla propios y, si se pide, un borrador con fecha propuesta por cada uno. Flujo: slots (huecos del diseño y, con brands:read, cuentas) -> preview (mapeo propuesto y problemas por fila, sin crear nada) -> create -> get hasta que status sea completed. Una fila con problemas no detiene el resto: corrígela con retry (items[].values). Los borradores nunca se programan ni se publican solos. slots, preview, list y get requieren designs:read; create, cancel y retry, designs:write; con publication, preview pide también brands:read, y create y retry, posts:write.')]
class BatchDesigns extends SchedulerTool
{
    private const READ = ['slots', 'preview', 'list', 'get'];

    private const ACTIONS = [...self::READ, 'create', 'cancel', 'retry'];

    protected function ability(): string
    {
        return Abilities::DESIGNS_WRITE;
    }

    /** El permiso que falta, para que el control común lo deniegue y lo audite. */
    protected function abilityFor(Request $request): string
    {
        if (in_array($request->get('action'), self::READ, true)) {
            return $request->user()->tokenCan(Abilities::DESIGNS_READ) && $request->get('publication') !== null && ! $request->user()->tokenCan(Abilities::BRANDS_READ)
                ? Abilities::BRANDS_READ : Abilities::DESIGNS_READ;
        }

        return $request->user()->tokenCan(Abilities::DESIGNS_WRITE) && $request->get('publication') !== null && ! $request->user()->tokenCan(Abilities::POSTS_WRITE)
            ? Abilities::POSTS_WRITE : Abilities::DESIGNS_WRITE;
    }

    protected function resource(): ?string
    {
        return 'studio_bulk_run';
    }

    public function schema(JsonSchema $schema): array
    {
        $uuid = fn (string $description) => $schema->string()->format(PublicId::FORMAT)->description($description);

        return ['action' => $schema->string()->enum(self::ACTIONS)->required(),
            'design_id' => $uuid('slots, preview y create: UUID del diseño o plantilla'),
            'run_id' => $uuid('get, cancel y retry: UUID del lote')]
            + $this->brandSchema($schema, 'list: marca de los lotes') + [
                'limit' => $schema->integer()->min(1)->max(CursorPage::MAX_LIMIT)->description('list: cuántos devolver (por defecto 20)'),
                'cursor' => $schema->string()->description('list: el next_cursor de la página anterior'),
                'revision' => $schema->integer()->min(1)->description('create: revisión revisada; si el diseño cambió, responde 409'),
                'name' => $schema->string()->max(255)->description('create: nombre del lote y de la carpeta de sus diseños'),
                'request_key' => $schema->string()->max(120)->description('create: clave única de la petición (letras, números . _ : -). Repetirla con el mismo contenido devuelve el mismo lote'),
                'source' => $schema->object([
                    'dataset_id' => $uuid('Tabla guardada de la marca (alternativa a columns y rows)'),
                    'revision' => $schema->integer()->min(1)->description('Revisión de la tabla guardada; por defecto, la actual'),
                    'columns' => $schema->array()->items($schema->string())->description('Nombres de columna, sin repetir'),
                    'rows' => $schema->array()->items($schema->array()->items($schema->string()))->description('Filas de texto en el orden de columns. Una imagen se cita por el nombre o el UUID de un archivo de los recursos de la marca'),
                ])->description('preview y create: la tabla'),
                'mapping' => $schema->object([
                    'slots' => $schema->array()->items($schema->object(['slot' => $schema->string()->description('key que devuelve slots')->required(), 'column' => $schema->string()->required()])),
                    'name_column' => $schema->string()->description('Columna con el nombre de cada diseño'),
                ])->description('Qué columna rellena cada hueco. Obligatorio en create; en preview, sin él se propone uno'),
                'publication' => $schema->object([
                    'targets' => $schema->array()->items($schema->object(['account_id' => $uuid('UUID de la cuenta')->required(), 'content_type' => $schema->string()->description('Por defecto, el primero que admite la cuenta'),
                        'options' => $schema->object(['pinterest_board_id' => $schema->string()->description('Obligatorio en Pinterest')])])),
                    'text_column' => $schema->string()->description('Columna con el texto de la publicación'),
                    'schedule' => $schema->object([
                        'mode' => $schema->string()->enum(['column', 'cadence', 'weekdays'])->required(),
                        'column' => $schema->string()->description('column: columna con la fecha (AAAA-MM-DD HH:MM o DD/MM/AAAA HH:MM)'),
                        'start_date' => $schema->string()->description('cadence y weekdays: primer día, AAAA-MM-DD'), 'time' => $schema->string()->description('cadence y weekdays: HH:MM en la hora de la marca'),
                        'every_days' => $schema->integer()->min(1)->max(365)->description('cadence: días entre publicaciones'),
                        'weekdays' => $schema->array()->items($schema->integer()->min(1)->max(7))->description('weekdays: 1 lunes … 7 domingo'),
                    ])->description('Fecha propuesta de cada borrador; sin ella quedan sin fecha'),
                ])->description('preview y create: borradores que se crean con cada diseño'),
                'export' => $schema->boolean()->description('create: false crea solo los diseños, sin exportarlos (por defecto true)'),
                'format' => $schema->string()->enum(StudioWatermark::FORMATS)->description('create: formato de imagen; por defecto PNG; con publication, JPEG salvo que el fondo del diseño sea transparente y todas las redes admitan PNG'),
                'quality' => $schema->number()->min(0.1)->max(1),
                'watermark' => $schema->boolean()->description('preview y create: añadir la marca de agua del kit; por defecto, si la marca la tiene activa'),
                'items' => $schema->array()->items($schema->object([
                    'id' => $uuid('UUID de la fila')->required(),
                    'values' => $schema->array()->items($schema->object(['column' => $schema->string()->required(), 'value' => $schema->string()->required()]))->description('Celdas corregidas'),
                    'scheduled_at' => $schema->string()->description('Nueva fecha local AAAA-MM-DDTHH:MM (solo con cadencia o días de la semana)'),
                ]))->description('retry: filas concretas; sin ellas, todas las que no terminaron'),
            ];
    }

    protected function run(Request $request, User $user): array
    {
        $action = $request->validate(['action' => ['required', 'in:'.implode(',', self::ACTIONS)]])['action'];
        $runs = app(BulkRuns::class);
        if ($action === 'list') {
            return $runs->list($user, $this->brandFrom($request, $user), $request->validate(CursorPage::RULES));
        }
        if (in_array($action, ['slots', 'preview', 'create'], true)) {
            $design = $this->owned(Design::class, $user, $request->get('design_id'), 'design_id', 'Diseño', masculine: true);
            if ($action === 'create') {
                $result = $runs->create($user, $design, $request->validate(BulkInput::createRules()), Audience::External);

                return $runs->present($user, $result['run']) + ['created' => $result['created']];
            }

            // Los documentos resueltos son para dibujarlos en la web: aquí bastan los datos, los problemas y las cuentas.
            return Arr::except($runs->preview($user, $design, $action === 'slots' ? [] : $request->validate(BulkInput::previewRules()), Audience::External, $user->tokenCan(Abilities::BRANDS_READ)), ['previews', 'assets']);
        }

        $run = $this->owned(StudioBulkRun::class, $user, $request->get('run_id'), 'run_id', 'Lote', masculine: true);
        if ($action === 'retry' && $run->publication !== null && ! $user->tokenCan(Abilities::POSTS_WRITE)) {
            throw new MissingAbilityException([Abilities::POSTS_WRITE]);
        }

        return $runs->present($user, match ($action) {
            'cancel' => $runs->cancel($user, $run),
            'retry' => $runs->retry($user, $run, $request->validate(BulkInput::retryRules())),
            default => $run,
        });
    }
}
