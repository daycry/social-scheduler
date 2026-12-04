<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Studio\StudioAudio;
use App\Services\Studio\StudioAudioProbeUnavailable;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('manage_studio_audio')]
#[Description('Para audio remoto usa import_url con un archivo MP3, WAV, M4A, AAC u Ogg. Devuelve un recurso listo. Para archivos locales solicita un ticket con start, transfiere los bytes y valida con complete. Límite de 100 MiB y 3600 s. Usa el audio listo en timeline.audio_tracks. Envía las peticiones a URLs de almacenamiento sin Bearer. get/list requieren designs:read y los cambios designs:write.')]
class ManageStudioAudio extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::DESIGNS_WRITE;
    }

    protected function abilityFor(Request $request): string
    {
        return in_array($request->get('action'), ['list', 'get'], true) ? Abilities::DESIGNS_READ : Abilities::DESIGNS_WRITE;
    }

    protected function resource(): ?string
    {
        return 'brand';
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->brandSchema($schema) + [
            'action' => $schema->string()->enum(['start', 'complete', 'list', 'get', 'import_url'])->required(),
            'url' => $schema->string()->description('URL pública HTTP(S) de descarga directa para import_url.'),
            'media_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del recurso multimedia'), 'name' => $schema->string(),
            'mime' => $schema->string()->enum(StudioAudio::MIMES)->description('MIME para la acción start.'),
            'size' => $schema->integer()->min(1)->max(104857600)->description('Tamaño en bytes para la acción start.'),
            'parts' => $schema->array()->items($schema->object(['number' => $schema->integer()->min(1)->max(10000)->required(), 'etag' => $schema->string()->required()])),
            'query' => $schema->string(), 'page' => $schema->integer()->min(1), 'per_page' => $schema->integer()->min(1)->max(100),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        if (array_diff(array_keys($request->all()), ['brand', 'brand_id', 'action', 'media_id', 'name', 'mime', 'size', 'parts', 'query', 'page', 'per_page', 'url'])) {
            throw ValidationException::withMessages(['audio' => ['No se admiten rutas ni contenido base64. Para una URL pública, usa import_url.']]);
        }
        if ($request->get('action') === 'import_url' && array_intersect_key($request->all(), ['mime' => true, 'size' => true])) {
            throw ValidationException::withMessages(['audio' => ['import_url no admite mime ni size. Usa esos campos con start.']]);
        }
        $data = $request->validate(['action' => ['required', 'in:start,complete,list,get,import_url'],
            'url' => ['required_if:action,import_url', 'prohibited_unless:action,import_url', 'string', 'max:2048'],
            'media_id' => ['required_if:action,get,complete', PublicId::FORMAT],
            'name' => ['required_if:action,start', 'string', 'max:255'], 'mime' => ['required_if:action,start', 'string'],
            'size' => ['required_if:action,start', 'integer', 'min:1'], 'parts' => ['sometimes', 'array'],
            'query' => ['sometimes', 'nullable', 'string'], 'page' => ['sometimes', 'integer'], 'per_page' => ['sometimes', 'integer']]);
        $brand = $this->brandFrom($request, $user);
        $audio = app(StudioAudio::class);
        if ($data['action'] === 'start') {
            return $audio->start($user, $brand, array_intersect_key($data, array_flip(['name', 'mime', 'size'])), true);
        }
        if ($data['action'] === 'list') {
            return $audio->listing($user, $brand, array_intersect_key($data, array_flip(['query', 'page', 'per_page'])), true);
        }
        if ($data['action'] === 'import_url') {
            $asset = $audio->importFromUrl($user, $brand, $data['url'], $data['name'] ?? null);

            return ['asset' => $audio->present($brand, $asset, true)];
        }
        $mediaId = $this->owned(MediaAsset::class, $user, $data['media_id'], 'media_id', 'Recurso', masculine: true)->id;
        try {
            $asset = $data['action'] === 'get' ? $audio->owned($user, $brand, $mediaId)
                : $audio->complete($user, $brand, $mediaId, array_intersect_key($data, ['parts' => true]));
        } catch (StudioAudioProbeUnavailable $e) {
            abort(503, $e->getMessage());
        }

        return ['asset' => $audio->present($brand, $asset, true)];
    }
}
