<?php

namespace App\Mcp\Tools;

use App\Enums\Audience;
use App\Mcp\Abilities;
use App\Models\Autolist;
use App\Models\MediaAsset;
use App\Models\PostTemplate;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\AutolistService;
use App\Services\ExternalAccess;
use App\Support\CursorPage;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('manage_autolist')]
#[Description('Autolistas: colas de contenido con franjas semanales que generan publicaciones programadas. action: list (las del usuario, opcionalmente de una marca; paginado por cursor con limit y cursor), create (brand, name, targets [{account_id, content_type}], slots [{day 1-7, time HH:MM en la zona de la marca}], recycle, rss_url opcional: feed RSS/Atom cuyas entradas nuevas se añaden a la cola en cada generación), update (autolist_id; active, recycle y/o rss_url; vacío quita el feed), delete (autolist_id; las publicaciones ya generadas se conservan), add_item (autolist_id y post_template_id de una plantilla de la marca, o text y/o media ids propios de list_media), remove_item (autolist_id, item_id) y generate (autolist_id: crea ya las publicaciones de los próximos días; idempotente). list requiere posts:read; el resto, posts:write.')]
class ManageAutolist extends SchedulerTool
{
    private const ACTIONS = ['list', 'create', 'update', 'delete', 'add_item', 'remove_item', 'generate'];

    protected function ability(): string
    {
        return Abilities::POSTS_READ;
    }

    protected function abilityFor(Request $request): string
    {
        return $request->get('action') === 'list' ? Abilities::POSTS_READ : Abilities::POSTS_WRITE;
    }

    protected function resource(): ?string
    {
        return 'autolist';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(self::ACTIONS)->required(),
            ...$this->brandSchema($schema, 'Marca (create; filtro en list)'),
            'autolist_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la autolista. update, delete, add_item, remove_item, generate'),
            'name' => $schema->string()->description('create: nombre (hasta 120 caracteres)'),
            'recycle' => $schema->boolean()->description('create/update: volver a empezar la cola al acabarla'),
            'active' => $schema->boolean()->description('update: activa o pausa la lista'),
            'rss_url' => $schema->string()->description('create/update: URL http(s) de un feed RSS o Atom público (vacío en update lo quita). list devuelve rss_checked_at y rss_error del último sondeo'),
            'targets' => $schema->array()->items($schema->object(['account_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la cuenta')->required(), 'content_type' => $schema->string()->required()]))->description('create: destinos; los tipos válidos salen de list_accounts'),
            'slots' => $schema->array()->items($schema->object(['day' => $schema->integer()->min(1)->max(7)->required(), 'time' => $schema->string()->description('HH:MM')->required()]))->description('create: franjas semanales (día ISO 1=lunes)'),
            'post_template_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la plantilla de publicación. add_item: plantilla de la Biblioteca de la marca'),
            'text' => $schema->string()->description('add_item: texto del elemento (si no hay plantilla)'),
            'media' => $schema->array()->items($schema->string()->format(PublicId::FORMAT))->description('add_item: UUID de recursos propios listos'),
            'item_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del elemento de la autolista. remove_item'),
            'limit' => $schema->integer()->description('list: cuantas devolver (1-100, por defecto 50)'),
            'cursor' => $schema->string()->description('list: el next_cursor de la página anterior'),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $action = $request->validate(['action' => ['required', 'in:'.implode(',', self::ACTIONS)]])['action'];
        $lists = app(AutolistService::class);

        if ($action === 'list') {
            $request->validate(CursorPage::RULES);
            $brand = $this->brandFrom($request, $user, required: false);
            [$rows, $page] = CursorPage::fetch($lists->query($user, $brand?->id, Audience::External)->reorder('id', 'desc'), $request->get('limit'), $request->get('cursor'), 'autolists:u'.$user->id.':b'.($brand?->id ?? 'all'));

            return ['autolists' => $rows->map(fn (Autolist $l) => $lists->present($l, Audience::External))->values()->all()] + $page;
        }

        if ($action === 'create') {
            $data = $request->validate(['targets.*.account_id' => ['required', PublicId::FORMAT]] + AutolistService::createRules());
            $brand = $this->brandFrom($request, $user);
            $data = PublicId::resolveFields($data, SocialAccount::ownedBy($user->id)->where('brand_id', $brand->id), ['targets.*.account_id']);
            ExternalAccess::assertTargets($user, $data['targets']);
            $list = $lists->create($user, $brand, $data['name'], $data['targets'], $data['slots'], (bool) ($data['recycle'] ?? false), $data['rss_url'] ?? null);

            return $lists->present($list, Audience::External);
        }

        /** @var Autolist $list */
        $list = $this->owned(Autolist::class, $user, $request->get('autolist_id'), 'autolist_id', 'Autolista');
        ExternalAccess::assertWritable($list);

        switch ($action) {
            case 'update':
                $data = $request->validate(['active' => ['sometimes', 'boolean'], 'recycle' => ['sometimes', 'boolean'], 'rss_url' => ['sometimes', ...AutolistService::RSS_URL_RULES]]);
                if ($data === []) {
                    throw new InvalidArgumentException('update necesita active, recycle y/o rss_url.');
                }
                $lists->update($list, $data);
                break;
            case 'delete':
                $lists->delete($list);

                return ['id' => $list->uuid, 'deleted' => true];
            case 'add_item':
                $data = $request->validate(['post_template_id' => ['nullable', PublicId::FORMAT], 'media.*' => [PublicId::FORMAT]] + AutolistService::itemRules());
                $data = PublicId::resolveFields($data, MediaAsset::ownedBy($user->id), ['media.*']);
                $templateId = PublicId::resolve(PostTemplate::ownedBy($user->id)->where('brand_id', $list->brand_id), $data['post_template_id'] ?? null, 'post_template_id');
                $lists->addItem($user, $list, $templateId, $data['text'] ?? null, $data['media'] ?? []);
                break;
            case 'remove_item':
                $lists->removeItem($list, PublicId::query($list->items()->getQuery(), $request->get('item_id'), 'item_id')->value('id') ?? 0);
                break;
            case 'generate':
                return ['id' => $list->uuid] + $lists->generate($list);
        }

        return $lists->present($list->fresh(), Audience::External);
    }
}
