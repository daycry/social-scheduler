<?php

namespace App\Mcp\Tools;

use App\Http\Requests\PostRequest;
use App\Mcp\Abilities;
use App\Models\Studio\DesignExport;
use App\Models\User;
use App\Services\ExternalAccess;
use App\Services\Studio\StudioAvControl;
use App\Services\Studio\StudioExports;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('manage_design_export')]
#[Description('Gestiona una exportación propia. get devuelve estado, progreso y enlace temporal cuando está lista. cancel y retry operan sobre MP4/GIF y conservan revisión y opciones. retry admite failed/cancelled. post crea un borrador con los medios listos. get requiere designs:read. Los cambios requieren designs:write y post también posts:write.')]
class ManageDesignExport extends SchedulerTool
{
    use PostPayload;

    protected function ability(): string
    {
        return Abilities::DESIGNS_WRITE;
    }

    protected function abilityFor(Request $request): string
    {
        if ($request->get('action') === 'get') {
            return Abilities::DESIGNS_READ;
        }
        // Return the missing permission so the shared gate denies/audits either missing capability.
        if ($request->get('action') === 'post' && ! $request->user()->tokenCan(Abilities::POSTS_WRITE)) {
            return Abilities::POSTS_WRITE;
        }

        return Abilities::DESIGNS_WRITE;
    }

    protected function resource(): ?string
    {
        return 'design_export';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['action' => $schema->string()->enum(['get', 'cancel', 'retry', 'post'])->required(),
            'export_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la exportación')->required(), 'text' => $schema->string()->max(100000),
            'targets' => $this->payloadSchema($schema)['targets']];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['action' => ['required', 'in:get,cancel,retry,post'], 'export_id' => ['required', PublicId::FORMAT],
            'text' => ['nullable', 'string', 'max:100000'], 'targets' => ['sometimes', 'array']]);
        $export = $this->owned(DesignExport::class, $user, $data['export_id'], 'export_id', 'Exportación');
        $exports = app(StudioExports::class);
        if ($data['action'] === 'post') {
            $payload = PostRequest::internalPayload($user, array_intersect_key($data, array_flip(['text', 'targets'])));
            ExternalAccess::assertTargets($user, $payload['targets'] ?? []);
            $post = $exports->createPost($user, $export, $payload);

            return ['post' => ['id' => $post->uuid, 'status' => $post->status->value, 'edit_url' => route('posts.edit', $post, absolute: false)]];
        }
        $current = match ($data['action']) {
            'cancel' => app(StudioAvControl::class)->cancel($user, $export),
            'retry' => app(StudioAvControl::class)->retry($user, $export),
            default => $export,
        };

        return $exports->present($user, $current);
    }
}
