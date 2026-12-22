<?php

namespace App\Services\Studio;

use App\Exceptions\PostValidationException;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\Design;
use App\Models\User;
use App\Services\Ai\AiTask;
use App\Services\Ai\Prompts;
use App\Services\AiAssistant;
use App\Services\Studio\Ai\ImageCanvas;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Automatizaciones de texto del estudio con Claude (T-14): titulares y copies desde un brief, rellenar una plantilla (`{{campo}}`, T-09)
 * desde una lista y sugerir texto alternativo de una imagen. Usa el servicio `AiAssistant` ya integrado (misma clave, modelo y cuota diaria).
 * La entrada del usuario viaja como DATO dentro de un JSON y toda respuesta se valida con un esquema estricto; nunca se crea nada sin que el usuario lo confirme.
 */
class StudioAiText
{
    public const MAX_ITEMS = 12;

    public function __construct(private readonly AiAssistant $ai, private readonly StudioAssets $assets, private readonly StudioService $studio) {}

    public function status(User $user): array
    {
        return $this->ai->status($user);
    }

    /** @return array{headlines: list<string>, copies: list<string>} */
    public function copy(User $user, Brand $brand, string $brief, int $count = 3): array
    {
        $this->assets->assertBrand($user, $brand);
        $brief = trim($brief);
        if ($brief === '' || mb_strlen($brief) > AiAssistant::MAX_BRIEF) {
            throw ValidationException::withMessages(['brief' => ['Describe la idea en '.AiAssistant::MAX_BRIEF.' caracteres como máximo.']]);
        }
        $count = max(1, min(5, $count));
        $data = $this->run($user, AiTask::Copy, 'brief', [
            'marca' => mb_substr($this->ai->redact($brand->name), 0, 120),
            'brief' => $this->ai->redact($brief),
            'cantidad' => $count,
        ] + $this->ai->brandContext($user, $brand), 700);
        if (! $this->isExact($data, ['headlines', 'copies'])) {
            throw $this->invalid('brief');
        }

        return ['headlines' => $this->strings($data['headlines'], $count, 80, 'brief'), 'copies' => $this->strings($data['copies'], $count, 300, 'brief')];
    }

    /**
     * Propone los valores de cada campo `{{campo}}` de una plantilla para cada elemento de una lista. No crea diseños: devuelve filas para revisar.
     *
     * @param  list<string>  $items
     * @return array{design_id: string, revision: int, fields: list<string>, rows: list<array{item: string, fields: array<string, string>}>}
     */
    public function fillTemplate(User $user, Design $design, array $items): array
    {
        $design = $this->studio->owned($user, $design);
        if (! $design->is_template) {
            throw ValidationException::withMessages(['design' => ['Selecciona una plantilla guardada.']]);
        }
        $fields = StudioTemplateFields::names((array) $design->document);
        if ($fields === []) {
            throw ValidationException::withMessages(['design' => ['Esta plantilla no tiene campos {{campo}} que rellenar.']]);
        }
        $items = array_values(array_filter(array_map(fn ($i) => is_string($i) ? trim($i) : '', $items), fn (string $i) => $i !== ''));
        if ($items === [] || count($items) > self::MAX_ITEMS || array_filter($items, fn (string $i) => mb_strlen($i) > 300) !== []) {
            throw ValidationException::withMessages(['items' => ['Escribe entre 1 y '.self::MAX_ITEMS.' elementos de hasta 300 caracteres.']]);
        }
        $data = $this->run($user, AiTask::Fill, 'items', [
            'campos' => $fields,
            'elementos' => array_map(fn (string $item) => $this->ai->redact($item), $items),
        ], 1500);
        if (! $this->isExact($data, ['filas']) || ! is_array($data['filas']) || ! array_is_list($data['filas']) || count($data['filas']) !== count($items)) {
            throw $this->invalid('items');
        }
        $rows = [];
        foreach ($data['filas'] as $index => $row) {
            if (! is_array($row) || ! $this->isExact($row, ['valores', 'elemento']) || $row['elemento'] !== $index + 1
                || ! is_array($row['valores']) || ! array_is_list($row['valores']) || count($row['valores']) !== count($fields)) {
                throw $this->invalid('items');
            }
            $values = [];
            foreach ($row['valores'] as $value) {
                if (! is_array($value) || ! $this->isExact($value, ['texto', 'campo']) || ! is_string($value['texto']) || mb_strlen($value['texto']) > 1000
                    || ! in_array($value['campo'], $fields, true) || array_key_exists($value['campo'], $values)) {
                    throw $this->invalid('items');
                }
                $values[$value['campo']] = trim($value['texto']);
            }
            $rows[] = ['item' => $items[$index], 'fields' => array_replace(array_fill_keys($fields, ''), $values)];
        }

        return ['design_id' => $design->uuid, 'revision' => (int) $design->revision, 'fields' => $fields, 'rows' => $rows];
    }

    /** Texto alternativo de una imagen vinculada a los Recursos de la marca (estudio). */
    public function altText(User $user, Brand $brand, int $mediaId): string
    {
        return $this->describe($user, $this->assets->owned($user, $brand, $mediaId));
    }

    /**
     * Texto alternativo (maximo 200 caracteres) de una imagen YA autorizada por el llamante (propia del usuario: estudio por Recursos de la marca,
     * compositor por propietario). Envia la imagen reducida a Claude, solo si el usuario lo pide.
     */
    public function describe(User $user, MediaAsset $media): string
    {
        if (! (bool) config('social.ai.vision', true)) {
            throw ValidationException::withMessages(['media_id' => ['El modelo configurado no admite imágenes.']]);
        }
        if (! $media->isReady() || $media->kind !== 'image' || ! in_array($media->mime, ['image/png', 'image/jpeg', 'image/webp'], true) || $media->width * $media->height > (int) config('studio.images.max_pixels', 16000000)
            || (int) $media->size > (int) config('studio.ai.max_input_bytes', 20 * 1024 * 1024)) {
            throw ValidationException::withMessages(['media_id' => ['Selecciona una imagen PNG, JPEG o WebP propia.']]);
        }
        [$png] = ImageCanvas::normalize((string) Storage::disk($media->disk)->get($media->path), 1024);
        $content = [
            ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => base64_encode($png)]],
            ['type' => 'text', 'text' => 'Describe la imagen.'],
        ];
        $data = $this->run($user, AiTask::Alt, 'media_id', $content, 200);
        if (! $this->isExact($data, ['text']) || ! is_string($data['text'])) {
            throw $this->invalid('media_id');
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', $data['text']));
        if (mb_strlen($text) > 200) {
            $space = mb_strrpos(mb_substr($text, 0, 201), ' ');
            $text = $space === false ? '' : mb_substr($text, 0, $space);
        }
        if ($text === '') {
            throw $this->invalid('media_id');
        }

        return $text;
    }

    private function run(User $user, AiTask $task, string $field, array $content, int $maxTokens): array
    {
        try {
            return $this->ai->complete($user, $task, $field, Prompts::for($task), $content, $maxTokens);
        } catch (PostValidationException $e) {
            throw ValidationException::withMessages($e->errors());
        }
    }

    /** @param array<mixed> $data @param list<string> $keys */
    private function isExact(array $data, array $keys): bool
    {
        return ! array_is_list($data) && array_diff(array_keys($data), $keys) === [] && array_diff($keys, array_keys($data)) === [];
    }

    /** @return list<string> */
    private function strings(mixed $value, int $count, int $max, string $field): array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            throw $this->invalid($field);
        }
        $out = [];
        foreach (array_slice($value, 0, $count) as $text) {
            if (! is_string($text) || trim($text) === '' || mb_strlen($text) > $max) {
                throw $this->invalid($field);
            }
            $out[] = trim($text);
        }

        return $out;
    }

    private function invalid(string $field): ValidationException
    {
        return ValidationException::withMessages([$field => ['El asistente devolvió una respuesta que no se puede usar. Inténtalo de nuevo.']]);
    }
}
