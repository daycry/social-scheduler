<?php

namespace App\Mcp\Tools;

use App\Enums\Audience;
use App\Http\Requests\PostRequest;
use App\Mcp\Abilities;
use App\Models\PostSeries;
use App\Models\User;
use App\Services\PostWorkflowActions;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('manage_post_series')]
#[Description('Series recurrentes: list, get(series_id), create(brand_id + frequency diaria|semanal|mensual, weekdays 1-7 si semanal, time_local HH:MM en la zona de la marca, starts_on, ends_on o max_occurrences, text, media, targets), update(series_id, mismos campos; cambia las ocurrencias futuras sin editar) y cancel(series_id; borra las futuras pendientes) y recover(series_id; opcional y explícito: rehace las fechas perdidas mientras la serie fallaba, solo las recientes). requires_approval=true hace que cada ocurrencia nazca como borrador pendiente de aprobación; pasarlo a false en update programa las pendientes y exige ademas posts:approve. Las ocurrencias son publicaciones normales: editar una (update_post) la saca de la serie.')]
class ManagePostSeries extends SchedulerTool
{
    use PostPayload;

    protected function ability(): string
    {
        return Abilities::POSTS_WRITE;
    }

    protected function abilityFor(Request $request): string
    {
        return in_array($request->get('action'), ['list', 'get'], true) ? Abilities::POSTS_READ : Abilities::POSTS_WRITE;
    }

    protected function resource(): ?string
    {
        return 'post';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['action' => $schema->string()->enum(['list', 'get', 'create', 'update', 'cancel', 'recover'])->required(), 'series_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la serie'), 'brand_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la marca'), 'frequency' => $schema->string()->enum(['diaria', 'semanal', 'mensual']), 'weekdays' => $schema->array()->items($schema->integer()), 'time_local' => $schema->string()->description('HH:MM'), 'starts_on' => $schema->string()->description('YYYY-MM-DD'), 'ends_on' => $schema->string()->nullable(), 'max_occurrences' => $schema->integer()->nullable(), 'text' => $schema->string(), 'media' => $schema->array()->items($schema->string()->format(PublicId::FORMAT))->description('UUID de los recursos'), 'targets' => $this->payloadSchema($schema)['targets'], 'requires_approval' => $schema->boolean()];
    }

    protected function run(Request $request, User $user): array
    {
        $actions = app(PostWorkflowActions::class);

        $action = (string) $request->get('action');
        $input = $request->all();
        $request->validate(['brand_id' => ['nullable', PublicId::FORMAT], 'series_id' => ['nullable', PublicId::FORMAT]]);
        $id = in_array($action, ['get', 'update', 'cancel', 'recover'], true)
            ? $this->owned(PostSeries::class, $user, $request->get('series_id'), 'series_id', 'Serie')->id : null;
        if ($action === 'create') {
            $input['brand_id'] = $this->brandFrom($request, $user)->id;
        }
        if (in_array($action, ['create', 'update'], true)) {
            $input = PostRequest::internalPayload($user, $input);
        }

        return match ($action) {
            'list' => $actions->seriesIndex($user, Audience::External),
            'get' => $actions->seriesShow($user, Audience::External, $id),
            'create' => $actions->seriesStore($user, Audience::External, $input),
            'update' => $actions->seriesUpdate($user, Audience::External, $id, $input),
            'cancel' => $actions->seriesCancel($user, Audience::External, $id),
            'recover' => $actions->seriesRecover($user, Audience::External, $id),
            default => throw new \InvalidArgumentException('action debe ser list, get, create, update, cancel o recover.'),
        };
    }
}
