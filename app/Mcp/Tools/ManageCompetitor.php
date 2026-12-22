<?php

namespace App\Mcp\Tools;

use App\Connectors\Network;
use App\Enums\Audience;
use App\Mcp\Abilities;
use App\Models\Competitor;
use App\Models\User;
use App\Services\CompetitorService;
use App\Services\ExternalAccess;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('manage_competitor')]
class ManageCompetitor extends SchedulerTool
{
    /** Las redes admitidas salen de las fuentes de competidores disponibles, no de una lista. */
    public function description(): string
    {
        return 'Alta y baja de competidores de una marca (la comparativa la da compare_competitors). action: add (brand o brand_id, username publico de la cuenta, network '.app(CompetitorService::class)->networksHelp().'; consulta el perfil público en la red y respeta el máximo de competidores por marca) o remove (competitor_id, el id que devuelve compare_competitors: deja de seguirlo y BORRA su histórico, es IRREVERSIBLE desde aquí: exige confirm: true y la confirmación humana explícita antes de llamarla). Ambas requieren competitors:write (posts:write no basta).';
    }

    protected function ability(): string
    {
        return Abilities::COMPETITORS_WRITE;
    }

    protected function resource(): ?string
    {
        return 'competitor';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['add', 'remove'])->required(),
            ...$this->brandSchema($schema, 'add: marca'),
            'username' => $schema->string()->description('add: @usuario, enlace del perfil o identificador de la cuenta publica'),
            'network' => $schema->string()->enum(array_map(fn ($n) => $n->value, app(CompetitorService::class)->networks(Audience::External)))->description('add: red del competidor (por defecto instagram)'),
            'competitor_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del competidor. remove: id del competidor'),
            'confirm' => $schema->boolean()->description('remove: debe ser true; la baja borra el histórico del competidor'),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $competitors = app(CompetitorService::class);
        $brand = $request->get('action') === 'add' ? $this->brandFrom($request, $user) : null;
        if ($brand !== null) {
            ExternalAccess::assertNetwork(is_string($request->get('network')) ? $request->get('network') : null);
        }
        $data = $request->validate([
            'action' => ['required', 'in:add,remove'],
            'network' => ['nullable', 'in:'.implode(',', array_map(fn (Network $n) => $n->value, $competitors->networks(Audience::External)))],
        ]);

        if ($brand === null) {
            if ($request->get('confirm') !== true) {
                throw new InvalidArgumentException('La baja de un competidor borra su histórico y no se puede deshacer: confirm debe ser true tras la confirmación humana. No se ha borrado nada.');
            }
            /** @var Competitor $competitor */
            $competitor = $this->owned(Competitor::class, $user, $request->get('competitor_id'), 'competitor_id', 'Competidor', masculine: true);
            ExternalAccess::assertNetwork($competitor->network);
            $competitors->remove($competitor);

            return ['id' => $competitor->uuid, 'removed' => true];
        }

        $username = $request->validate(['username' => ['required', 'string', 'max:300']])['username'];
        $competitor = $competitors->add($user, $brand, $username, Network::tryFrom((string) ($data['network'] ?? '')) ?? Network::Instagram);

        return ['id' => $competitor->uuid, 'brand_id' => $brand->uuid, 'network' => $competitor->network->value, 'username' => $competitor->username, 'name' => $competitor->name];
    }
}
