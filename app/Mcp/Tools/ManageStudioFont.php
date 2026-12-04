<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\Studio\StudioFont;
use App\Models\User;
use App\Services\Studio\StudioFonts;
use App\Support\PublicId;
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
#[Description('Gestiona tipografías privadas de la marca. Prefiere import_url para TTF, OTF, WOFF o WOFF2 de hasta 8 MiB. list devuelve el UUID en id, family y weight por cara. Usa el UUID como font_id en el documento. delete devuelve 409 si hay referencias. list/get y file_url requieren designs:read. Los cambios requieren designs:write.')]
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
            'family' => $schema->string()->description('Familia opcional para import_url. Por defecto se sondea la familia tipográfica.'),
            'weight' => $schema->integer()->min(100)->max(900)->description('Peso opcional para import_url. Por defecto se lee OS/2.usWeightClass.'),
            'font_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la fuente'), 'name' => $schema->string(),
            'file_base64' => $schema->string()->description('Archivo local de hasta 8 MiB en base64, solo para upload.'),
            'query' => $schema->string(), 'page' => $schema->integer()->min(1), 'per_page' => $schema->integer()->min(1)->max(100), 'archived' => $schema->boolean(),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['action' => ['required', 'in:list,get,upload,delete,archive,restore,import_url'],
            'url' => ['required_if:action,import_url', 'prohibited_unless:action,import_url', 'string', 'max:2048'],
            'family' => ['sometimes', 'string'], 'weight' => ['sometimes', 'integer'],
            'font_id' => ['required_unless:action,list,upload,import_url', PublicId::FORMAT], 'name' => ['sometimes', 'nullable', 'string', 'max:255'],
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
        $fontId = PublicId::query(StudioFont::ownedBy($user->id)->where('brand_id', $brand->id), $data['font_id'], 'font_id')->firstOrFail()->id;
        if ($data['action'] === 'delete') {
            $fonts->delete($user, $brand, $fontId);

            return ['deleted' => true];
        }
        $font = $data['action'] === 'get' ? $fonts->owned($user, $brand, $fontId) : $fonts->archive($user, $brand, $fontId, $data['action'] === 'archive');

        return ['font' => $fonts->present($font, true)];
    }
}
