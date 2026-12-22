<?php

namespace App\Mcp\Tools;

use App\Connectors\Network;
use App\Enums\Audience;
use App\Mcp\Abilities;
use App\Models\CalendarView;
use App\Models\User;
use App\Services\CalendarService;
use App\Services\CalendarViewService;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_calendar')]
#[Description('Calendario de publicaciones (semana, mes o lista) filtrable por marca, red y estado. view acepta week|month|list o el UUID de una vista guardada (list_calendar_views): con el UUID se aplican sus filtros (marca, red, estado y vista) y mandan sobre los demás filtros; la fecha se conserva.')]
#[IsReadOnly]
class GetCalendar extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::POSTS_READ;
    }

    protected function resource(): ?string
    {
        return 'post';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'view' => $schema->anyOf([
                $schema->string()->enum(CalendarService::VIEWS),
                $schema->string()->format(PublicId::FORMAT)->description('UUID de una vista guardada (list_calendar_views)'),
            ])->description('week (por defecto), month, list o el UUID de una vista guardada'),
            'date' => $schema->string()->description('Fecha ancla YYYY-MM-DD (por defecto hoy)'),
            ...$this->brandSchema($schema, 'Filtrar por marca'),
            'network' => $schema->string()->description(Network::externalListing()),
            'status' => $schema->string()->description('Filtrar por estado (borrador, programada, publicada, fallida...)'),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $filters = $request->all(['view', 'date', 'network', 'status']);
        $view = $filters['view'] ?? null;
        $saved = null;
        $request->validate(['brand_id' => ['nullable', PublicId::FORMAT]]);

        if ($view !== null && $view !== '' && ! in_array($view, CalendarService::VIEWS, true)) {
            /** @var CalendarView $saved */
            $saved = $this->owned(CalendarView::class, $user, $view, 'view', 'Vista');
            $filters['view'] = null;
        }

        // El servicio solo conoce las marcas del usuario: una ajena responde como inexistente. Con `view=<uuid>` la marca la pone la
        // vista guardada, así que un `brand` suelto no se resuelve (ni falla) antes que ella.
        $filters['brand_id'] = $saved ? null : $this->brandFrom($request, $user, required: false)?->id;

        if ($saved) {
            $filters = array_merge(array_diff_key($filters, array_flip(['network', 'status', 'view'])), [], app(CalendarViewService::class)->filtersFor($user, $saved));
        }

        $calendar = app(CalendarService::class)->build($user, $filters, Audience::External);
        $this->attributeBrand(isset($filters['brand_id']) ? (int) $filters['brand_id'] : null);

        return $calendar;
    }
}
