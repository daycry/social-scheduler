<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\User;
use App\Services\Studio\StudioFonts;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

#[Name('manage_studio_font')]
#[Description('Tipografías privadas de la marca. Usa import_url con una URL pública directa TTF, OTF, WOFF o WOFF2 de hasta 8 MiB. family y weight (100–900) son opcionales y se obtienen del archivo por defecto. list devuelve family y weight por archivo. En texto, font_id fija el archivo; sin ID, fontFamily y fontWeight entero de 100-900 en pasos de 100 eligen la cara privada exacta, la biblioteca si cubre el peso o la cara privada más cercana, en ese orden. upload admite file_base64. list/get requieren designs:read. import_url/upload/delete/archive/restore requieren designs:write. delete rechaza referencias históricas con 409. file_url requiere Bearer designs:read.')]
class ManageStudioFont extends SchedulerTool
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
            'action' => $schema->string()->enum(['list', 'get', 'upload', 'delete', 'archive', 'restore', 'import_url'])->required(),
            'url' => $schema->string()->description('URL pública HTTP(S) de descarga directa para import_url.'),
            'family' => $schema->string()->description('Familia opcional para import_url. Por defecto se lee del archivo.'),
            'weight' => $schema->integer()->min(100)->max(900)->description('Peso opcional para import_url. Por defecto se lee del archivo.'),
            'font_id' => $schema->integer()->min(1), 'name' => $schema->string(), 'file_base64' => $schema->string(),
            'query' => $schema->string(), 'page' => $schema->integer()->min(1), 'per_page' => $schema->integer()->min(1)->max(100), 'archived' => $schema->boolean(),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['action' => ['required', 'in:list,get,upload,delete,archive,restore,import_url'],
            'url' => ['required_if:action,import_url', 'prohibited_unless:action,import_url', 'string', 'max:2048'],
            'family' => ['sometimes', 'string'], 'weight' => ['sometimes', 'integer'],
            'font_id' => ['required_unless:action,list,upload,import_url', 'integer', 'min:1'], 'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'file_base64' => ['required_if:action,upload', 'prohibited_if:action,import_url', 'string', 'max:11184812'],
            'query' => ['sometimes', 'string'], 'page' => ['sometimes', 'integer'], 'per_page' => ['sometimes', 'integer'], 'archived' => ['sometimes', 'boolean']]);
        $brand = $this->brandFrom($request, $user);
        $fonts = app(StudioFonts::class);
        if ($data['action'] === 'list') {
            return $fonts->listing($user, $brand, array_intersect_key($data, array_flip(['query', 'page', 'per_page', 'archived'])), true);
        }
        if ($data['action'] === 'import_url') {
            try {
                $font = $fonts->importFromUrl($user, $brand, $data['url'], $data['family'] ?? null, $data['weight'] ?? null);
            } catch (HttpExceptionInterface $e) {
                if ($e->getStatusCode() !== 503) {
                    throw $e;
                }
                throw ValidationException::withMessages(['font' => [$e->getMessage().' Inténtalo de nuevo.']]);
            }

            return ['font' => $fonts->present($font, true)];
        }
        if ($data['action'] === 'upload') {
            $bytes = base64_decode($data['file_base64'], true);
            if ($bytes === false || strlen($bytes) > 8 * 1024 * 1024) {
                throw ValidationException::withMessages(['file_base64' => ['Indica un archivo base64 válido de hasta 8 MiB.']]);
            }
            $disk = Storage::disk('local');
            $path = 'studio-font-upload/'.$user->id.'/'.Str::uuid().'.bin';
            abort_unless($disk->put($path, $bytes), 503);
            try {
                $font = $fonts->upload($user, $brand, new UploadedFile($disk->path($path), 'upload.font', null, null, true), $data['name'] ?? null);
            } finally {
                $disk->delete($path);
            }

            return ['font' => $fonts->present($font, true)];
        }
        if ($data['action'] === 'delete') {
            $fonts->delete($user, $brand, $data['font_id']);

            return ['deleted' => true];
        }
        $font = $data['action'] === 'get' ? $fonts->owned($user, $brand, $data['font_id']) : $fonts->archive($user, $brand, $data['font_id'], $data['action'] === 'archive');

        return ['font' => $fonts->present($font, true)];
    }
}
