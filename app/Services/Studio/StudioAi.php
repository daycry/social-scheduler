<?php

namespace App\Services\Studio;

use App\Exceptions\OwnershipException;
use App\Exceptions\StorageQuotaExceeded;
use App\Jobs\Studio\RunStudioAiJob;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\BrandKit;
use App\Models\Studio\StudioAiJob;
use App\Models\User;
use App\Services\Ai\Prompts;
use App\Services\AiAssistant;
use App\Services\JobFailureNotifier;
use App\Services\MediaUploadService;
use App\Services\Studio\Ai\AiImageRequest;
use App\Services\Studio\Ai\AiProviderException;
use App\Services\Studio\Ai\AiProviders;
use App\Services\Studio\Ai\ImageCanvas;
use App\Services\Studio\Ai\ImageProvider;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * IA creativa (T-14): generar y editar imagenes con un proveedor configurable (OpenAI Images o Google), como trabajos asincronos
 * con estados queued → processing → ready | failed. El resultado se guarda como recurso de la marca (con proveedor, modelo y prompt).
 * Un unico servicio para web, API y MCP.
 */
class StudioAi
{
    public const KINDS = ['generate', 'edit', 'outpaint', 'variation'];

    public const ASPECTS = ['1:1', '3:2', '2:3', '16:9', '9:16'];

    public const STYLES = [
        'natural' => 'Acabado natural con colores, luces y texturas propios de la escena.',
        'photo' => 'Fotografía realista con luz natural, texturas creíbles y profundidad de campo coherente.',
        'illustration' => 'Ilustración digital de trazos definidos, formas legibles y sombras intencionadas.',
        '3d' => 'Render 3D con materiales suaves, volumen claro y sombras coherentes con la fuente de luz.',
        'minimal' => 'Composición minimalista con pocos elementos, contraste claro y espacio alrededor del sujeto.',
        'watercolor' => 'Acuarela con lavados translúcidos y bordes suaves. Deja que se vea la textura del papel.',
    ];

    private const MAX_GUIDELINES = 2000;

    public function __construct(
        private readonly StudioAssets $assets,
        private readonly AiProviders $providers,
        private readonly JobFailureNotifier $notifier,
        private readonly MediaUploadService $media,
        private readonly AiAssistant $assistant,
    ) {}

    /** Estado de la funcion para la UI y la API: nunca incluye claves. */
    public function status(User $user): array
    {
        $usage = $this->providers->usage($user);
        $providers = [];
        foreach ($this->providers->all() as $id => $provider) {
            $limit = $this->providers->limit($user, $id);
            $used = $usage['images'][$id] ?? 0;
            $configured = $provider->configured();
            $providers[] = ['id' => $id, 'label' => $provider->label(), 'model' => $provider->model(), 'configured' => $configured,
                'capabilities' => $configured ? $provider->capabilities() : [], 'daily_limit' => $limit, 'used' => $used,
                'remaining' => $configured ? max(0, min($limit - $used, $usage['remaining'])) : 0];
        }

        return ['configured' => in_array(true, array_column($providers, 'configured'), true), 'providers' => $providers,
            'quota' => ['daily_limit' => $usage['daily_limit'], 'used' => $usage['used'], 'remaining' => $usage['remaining']],
            'text' => $this->assistant->status($user, $usage),
            'aspects' => self::ASPECTS, 'styles' => array_keys(self::STYLES),
            'max_variants' => (int) config('studio.ai.max_variants', 4), 'max_prompt' => (int) config('studio.ai.max_prompt', 1000)];
    }

    public function create(User $user, Brand $brand, array $data): StudioAiJob
    {
        $this->assets->assertBrand($user, $brand);
        $allowed = ['kind', 'provider', 'prompt', 'aspect', 'style', 'count', 'media_id', 'mask', 'idempotency_key'];
        if (array_diff(array_keys($data), $allowed) !== []) {
            throw ValidationException::withMessages(['request' => ['La petición contiene propiedades no compatibles.']]);
        }
        $maxCount = (int) config('studio.ai.max_variants', 4);
        $data = Validator::make($data, [
            'kind' => ['required', 'in:'.implode(',', self::KINDS)],
            'provider' => ['required', 'in:openai,google'],
            'prompt' => ['nullable', 'string', 'max:'.(int) config('studio.ai.max_prompt', 1000)],
            'aspect' => ['nullable', 'in:'.implode(',', self::ASPECTS)],
            'style' => ['nullable', 'in:'.implode(',', array_keys(self::STYLES))],
            'count' => ['nullable', 'integer', 'min:1', 'max:'.$maxCount],
            'media_id' => ['nullable', 'integer', 'min:1'],
            'mask' => ['nullable', 'array:x,y,width,height'],
            'mask.*' => ['required', 'numeric', 'min:0', 'max:1'],
            'idempotency_key' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]{8,64}$/D'],
        ], [], ['prompt' => 'descripción'])->validate();
        $kind = $data['kind'];
        $prompt = trim((string) ($data['prompt'] ?? ''));
        if (in_array($kind, ['generate', 'edit'], true) && mb_strlen($prompt) < 3) {
            throw ValidationException::withMessages(['prompt' => ['Describe lo que quieres en al menos 3 caracteres.']]);
        }
        if ($kind === 'outpaint' && ! isset($data['aspect'])) {
            throw ValidationException::withMessages(['aspect' => ['Elige la proporción a la que ampliar el lienzo.']]);
        }
        if ($kind === 'edit') {
            $mask = $data['mask'] ?? null;
            if (! is_array($mask) || count($mask) !== 4 || $mask['width'] < 0.02 || $mask['height'] < 0.02 || $mask['x'] + $mask['width'] > 1.0001 || $mask['y'] + $mask['height'] > 1.0001) {
                throw ValidationException::withMessages(['mask' => ['Marca una zona válida de la imagen (al menos un 2 % de ancho y alto).']]);
            }
            $data['mask'] = array_map('floatval', $mask);
        } else {
            unset($data['mask']);
        }
        $provider = $this->providers->get($data['provider']);
        if (! $provider?->configured()) {
            throw ValidationException::withMessages(['provider' => ['Este proveedor de IA no está configurado en esta instalación.']]);
        }
        $capability = $kind === 'edit' ? 'edit' : $kind;
        if (! in_array($capability, $provider->capabilities(), true)) {
            throw ValidationException::withMessages(['kind' => [$provider->label().' no admite esta operación.']]);
        }
        $source = null;
        $inputSha = null;
        if ($kind !== 'generate') {
            if (empty($data['media_id'])) {
                throw ValidationException::withMessages(['media_id' => ['Selecciona una imagen de los recursos de esta marca.']]);
            }
            $source = $this->assets->owned($user, $brand, (int) $data['media_id']);
            if ($source->kind !== 'image' || ! in_array($source->mime, ['image/png', 'image/jpeg', 'image/webp'], true)
                || $source->width < 1 || $source->height < 1 || $source->width * $source->height > (int) config('studio.images.max_pixels', 16000000)
                || (int) $source->size > (int) config('studio.ai.max_input_bytes', 20 * 1024 * 1024)) {
                throw ValidationException::withMessages(['media_id' => ['Selecciona una imagen PNG, JPEG o WebP de hasta 16 megapíxeles y 20 MiB.']]);
            }
            $inputSha = $this->hash($source);
            if ($kind === 'outpaint') {
                [$a, $b] = array_map('intval', explode(':', (string) $data['aspect']));
                if (abs($source->width / $source->height - $a / $b) < 0.02) {
                    throw ValidationException::withMessages(['aspect' => ['La imagen ya tiene esa proporción. Elige otra para ampliar el lienzo.']]);
                }
            }
        } else {
            unset($data['media_id']);
        }
        $payload = ['kind' => $kind, 'provider' => $provider->id(), 'model' => $provider->model(), 'prompt' => $prompt, 'aspect' => $data['aspect'] ?? '1:1',
            'style' => $data['style'] ?? 'natural', 'count' => (int) ($data['count'] ?? 1), 'mask' => $data['mask'] ?? null, 'source' => $inputSha];
        $fingerprint = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $key = $data['idempotency_key'] ?? null;

        return DB::transaction(function () use ($user, $brand, $provider, $payload, $fingerprint, $key, $source, $inputSha, $kind, $prompt): StudioAiJob {
            // El alta de imágenes y la reserva de texto usan el mismo candado por usuario.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($key !== null && ($existing = StudioAiJob::ownedBy($user->id)->where('idempotency_key', $key)->first())) {
                if ($existing->fingerprint !== $fingerprint || (int) $existing->brand_id !== (int) $brand->id) {
                    throw ValidationException::withMessages(['idempotency_key' => ['Esa clave de idempotencia ya se usó con otra petición.']]);
                }

                return $existing;
            }
            $active = StudioAiJob::ownedBy($user->id)->whereIn('status', ['queued', 'processing']);
            if ($existing = (clone $active)->where('brand_id', $brand->id)->where('fingerprint', $fingerprint)->first()) {
                return $existing;
            }
            if ((clone $active)->count() >= (int) config('studio.ai.max_active_jobs', 5)) {
                throw ValidationException::withMessages(['prompt' => ['Ya hay varias imágenes de IA pendientes. Espera a que terminen antes de pedir otra.']]);
            }
            try {
                $this->media->assertQuotaAvailable($user, lock: true);
            } catch (StorageQuotaExceeded $error) {
                throw ValidationException::withMessages(['quota' => [$error->getMessage()]]);
            }
            $at = CarbonImmutable::now('UTC');
            $usage = $this->providers->usage($user, $at);
            $limit = $this->providers->limit($user, $provider->id());
            if (($usage['images'][$provider->id()] ?? 0) + $payload['count'] > $limit) {
                throw ValidationException::withMessages(['count' => ['Has alcanzado tu cuota diaria de imágenes con '.$provider->label().' ('.$limit.'). Se renueva mañana.']]);
            }
            if ($payload['count'] > $usage['remaining']) {
                throw ValidationException::withMessages(['count' => ['Has alcanzado tu cuota diaria de IA compartida entre texto e imágenes.']]);
            }
            // Conserva la identidad que ya está autorizada al reservar. La clave de idempotencia
            // sigue identificando la petición original aunque se edite el kit posteriormente.
            $params = ['aspect' => $payload['aspect'], 'style' => $payload['style'], 'mask' => $payload['mask']]
                + $this->imageBrandContext($user, $brand);
            $job = new StudioAiJob(['brand_id' => $brand->id, 'source_media_id' => $source?->id, 'kind' => $kind, 'provider' => $provider->id(), 'model' => $provider->model(),
                'prompt' => $prompt, 'params' => $params, 'count' => $payload['count'],
                'status' => 'queued', 'input_sha256' => $inputSha, 'fingerprint' => $fingerprint, 'idempotency_key' => $key]);
            $job->user_id = $user->id;
            $job->setCreatedAt($at);
            $job->save();
            RunStudioAiJob::dispatch($job->id)->afterCommit();

            return $job;
        });
    }

    public function find(User $user, Brand $brand, int $id): StudioAiJob
    {
        $this->assets->assertBrand($user, $brand);

        return StudioAiJob::ownedBy($user->id)->where('brand_id', $brand->id)->findOrFail($id);
    }

    public function present(User $user, Brand $brand, StudioAiJob $job, bool $api = false): array
    {
        $this->assets->assertBrand($user, $brand);
        $job = $this->find($user, $brand, $job->id);
        $outputs = [];
        if ($job->status === 'ready') {
            foreach ((array) $job->output_media_ids as $id) {
                try {
                    $media = $this->assets->ownedByUuid($user, $brand, $id);
                    if (! Storage::disk($media->disk)->exists($media->path)) {
                        continue;
                    }
                    $item = $this->assets->present($brand, $media);
                    if ($api) {
                        $item['preview_url'] = route('api.studio.assets.file', ['brand' => $brand->uuid, 'media' => $media->uuid], absolute: false);
                    }
                    $outputs[] = $item;
                } catch (ModelNotFoundException|OwnershipException) {
                    continue; // El medio ya no está disponible en esta marca.
                } catch (\Throwable $e) {
                    Log::warning('studio.ai_output_unavailable', ['media_id' => $id, 'exception' => $e::class]);
                }
            }
        }

        return array_replace($job->only(['kind', 'provider', 'model', 'prompt', 'count', 'status', 'attempts', 'error_code', 'error', 'created_at', 'updated_at']),
            ['id' => $job->uuid, 'brand_id' => $brand->uuid,
                'source_media_id' => MediaAsset::ownedBy($user->id)->whereKey($job->source_media_id)->value('uuid'), 'output_assets' => $outputs]);
    }

    /** Ejecuta el trabajo (cola, o sincrono en tests y E2E). Idempotente: solo un proceso reclama un trabajo `queued`. */
    public function process(int $id): void
    {
        if (StudioAiJob::withoutUserScope()->whereKey($id)->where('status', 'queued')->update(['status' => 'processing']) !== 1) {
            return;
        }
        $job = StudioAiJob::withoutUserScope()->findOrFail($id);
        $created = [];
        try {
            $user = User::findOrFail($job->user_id);
            $brand = Brand::ownedBy($user->id)->findOrFail($job->brand_id);
            $provider = $this->providers->get($job->provider);
            if (! $provider?->configured()) {
                throw new AiProviderException('not_configured');
            }
            $deadline = microtime(true) + (int) config('studio.ai.budget', 100);
            $this->media->assertQuotaAvailable($user);
            $request = $this->buildRequest($user, $brand, $job, $deadline);
            $images = $this->callWithRetries($provider, $request, $job, $deadline);
            foreach ($images as $bytes) {
                $created[] = $this->store($user, $brand, $job, $bytes);
            }
            $done = StudioAiJob::withoutUserScope()->whereKey($id)->where('status', 'processing')
                ->update(['status' => 'ready', 'output_media_ids' => json_encode(array_map(fn (MediaAsset $m) => $m->uuid, $created)), 'error_code' => null, 'error' => null]);
            if ($done === 1) {
                $this->notifier->aiDone(StudioAiJob::withoutUserScope()->findOrFail($id));
            }
            if ($done !== 1) {
                // Otro proceso (failed() del worker) ya cerro el trabajo como error: no dejar recursos huerfanos.
                $this->discard($created, $brand);
            }
        } catch (\Throwable $e) {
            $this->discard($created, $brand ?? null);
            $code = match (true) {
                $e instanceof AiProviderException => $e->errorCode,
                $e instanceof StorageQuotaExceeded => 'storage_quota',
                $e instanceof ValidationException => 'source_unavailable',
                default => 'processing_failed',
            };
            $expected = $e instanceof AiProviderException || $e instanceof StorageQuotaExceeded;
            if (! $expected) {
                Log::warning('studio.ai_job_failed', ['job' => $id, 'exception' => $e::class]);
            }
            $closed = StudioAiJob::withoutUserScope()->whereKey($id)->where('status', 'processing')
                ->update(['status' => 'failed', 'error_code' => $code, 'error' => $expected ? $e->getMessage() : self::errorMessage($code)]);
            if ($closed === 1) {
                $this->notifier->ai(StudioAiJob::withoutUserScope()->findOrFail($id));
            }
        }
    }

    /** @param list<MediaAsset> $media */
    private function discard(array $media, ?Brand $brand): void
    {
        foreach ($media as $item) {
            try {
                $this->media->delete($item, $brand);
            } catch (\Throwable $e) {
                Log::warning('studio.ai_discard_failed', ['media_id' => $item->id, 'exception' => $e::class]);
            }
        }
    }

    public static function errorMessage(string $code): string
    {
        return match ($code) {
            'source_unavailable' => 'La imagen original ya no está disponible o ha cambiado en esta marca.',
            'processing_interrupted' => 'El trabajo se interrumpió o superó el tiempo permitido. Puedes volver a intentarlo.',
            default => 'No se pudo completar la imagen. Vuelve a intentarlo.',
        };
    }

    private function buildRequest(User $user, Brand $brand, StudioAiJob $job, float $deadline): AiImageRequest
    {
        $params = (array) $job->params;
        $aspect = (string) ($params['aspect'] ?? '1:1');
        if ($job->kind === 'generate') {
            return new AiImageRequest('generate', $this->imagePrompt($job, $params, $aspect), $aspect, $job->count, deadline: $deadline);
        }
        $source = $this->assets->owned($user, $brand, (int) $job->source_media_id);
        if (! hash_equals((string) $job->input_sha256, $this->hash($source))) {
            throw ValidationException::withMessages(['media_id' => ['La imagen original ha cambiado.']]);
        }
        $side = (int) config('studio.ai.max_edit_side', 1536);
        [$png, $w, $h] = ImageCanvas::normalize((string) Storage::disk($source->disk)->get($source->path), $side);
        if ($job->kind !== 'outpaint') {
            $aspect = self::nearest($w, $h);
        }
        $prompt = $this->imagePrompt($job, $params, $aspect);
        if ($job->kind === 'edit') {
            $rect = (array) $params['mask'];

            return new AiImageRequest('edit', $prompt, $aspect, $job->count, $png, ImageCanvas::mask($w, $h, $rect), $deadline);
        }
        if ($job->kind === 'outpaint') {
            [$canvas, $mask] = ImageCanvas::outpaint($png, $aspect, $side);

            return new AiImageRequest('outpaint', $prompt, $aspect, $job->count, $canvas, $mask, $deadline);
        }

        return new AiImageRequest('variation', $prompt, $aspect, $job->count, $png, deadline: $deadline);
    }

    private function imageBrandContext(User $user, Brand $brand): array
    {
        $kit = BrandKit::ownedBy($user)->where('brand_id', $brand->id)->first(['guidelines', 'palette']);
        $guidelines = mb_substr(trim($this->assistant->redact((string) $kit?->guidelines)), 0, self::MAX_GUIDELINES);
        $palette = array_slice(array_values(array_filter($kit?->palette ?? [], fn ($color) => is_string($color) && preg_match('/\A#[0-9a-f]{6}\z/i', $color))), 0, 8);
        $identity = array_filter(['guidelines' => $guidelines, 'palette' => $palette]);

        return $identity === [] ? [] : ['identidad_marca' => $identity];
    }

    private function imagePrompt(StudioAiJob $job, array $params, string $aspect): string
    {
        $style = self::STYLES[$params['style'] ?? 'natural'] ?? self::STYLES['natural'];
        // Los trabajos ya en cola pueden guardar voz. Solo se leen los campos visuales de la instantánea.
        $identity = array_intersect_key((array) ($params['identidad_marca'] ?? []), array_flip(['guidelines', 'palette']));

        return Prompts::image($job->kind, $aspect, $style, $job->prompt, $identity);
    }

    private static function nearest(int $w, int $h): string
    {
        $ratio = $w / $h;

        return $ratio > 1.2 ? '3:2' : ($ratio < 0.83 ? '2:3' : '1:1');
    }

    /** @return list<string> */
    private function callWithRetries(ImageProvider $provider, AiImageRequest $request, StudioAiJob $job, float $deadline): array
    {
        $attempts = max(1, (int) config('studio.ai.attempts', 3));
        $backoff = array_values((array) config('studio.ai.backoff', [2, 6]));
        for ($n = 1; ; $n++) {
            StudioAiJob::withoutUserScope()->whereKey($job->id)->update(['attempts' => $n]);
            try {
                $images = $provider->request($request);
                if ($images === []) {
                    throw new AiProviderException('invalid_response');
                }

                return $images;
            } catch (AiProviderException $e) {
                if (! $e->retryable || $n >= $attempts) {
                    throw $e;
                }
                $wait = min(max($e->retryAfter, (int) ($backoff[$n - 1] ?? end($backoff) ?: 1)), (int) config('studio.ai.max_retry_after', 30));
                // El reintento (espera + una llamada minima) debe caber en el presupuesto del job; si no, se falla con el ultimo error.
                if (microtime(true) + $wait + 15 > $deadline) {
                    throw $e;
                }
                Sleep::for($wait)->seconds();
            }
        }
    }

    private function store(User $user, Brand $brand, StudioAiJob $job, string $bytes): MediaAsset
    {
        $mime = Ai\AbstractImageProvider::mime($bytes) ?? 'image/png';
        $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$mime];
        $media = new MediaAsset(['disk' => config('filesystems.media', 'local'), 'path' => 'media/'.$user->id.'/'.Str::lower((string) Str::ulid()).'.'.$ext,
            'original_name' => 'ia-'.Str::slug(Str::limit($job->prompt, 40, '')).'-'.$job->id.'.'.$ext, 'mime' => $mime, 'kind' => 'image', 'declared_size' => strlen($bytes),
            'status' => MediaAsset::STATUS_PENDING, 'source' => 'ai',
            'source_ref' => json_encode(['provider' => $job->provider, 'model' => $job->model, 'prompt' => Str::limit($job->prompt, 150, ''), 'job' => $job->uuid], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        $media->user_id = $user->id;
        $this->media->saveReserved($user, $media);
        try {
            if (! Storage::disk($media->disk)->put($media->path, $bytes)) {
                throw new \RuntimeException('No se pudo guardar la imagen.');
            }
            $media = $this->media->finalize($media);
            if (! $media->isReady()) {
                throw new \RuntimeException('La imagen no superó la validación.');
            }
            $this->assets->attach($user, $brand, $media->id);
        } catch (\Throwable $e) {
            $this->discard([$media], null);

            throw $e;
        }

        return $media;
    }

    private function hash(MediaAsset $source): string
    {
        $stream = Storage::disk($source->disk)->readStream($source->path);
        if (! is_resource($stream)) {
            throw ValidationException::withMessages(['media_id' => ['No se pudo leer la imagen original.']]);
        }
        try {
            $hash = hash_init('sha256');
            $bytes = 0;
            while (! feof($stream)) {
                $chunk = fread($stream, 1024 * 1024);
                if ($chunk === false) {
                    throw ValidationException::withMessages(['media_id' => ['No se pudo leer la imagen original.']]);
                }
                $bytes += strlen($chunk);
                if ($bytes > (int) config('studio.ai.max_input_bytes', 20 * 1024 * 1024)) {
                    throw ValidationException::withMessages(['media_id' => ['La imagen supera el máximo de 20 MiB.']]);
                }
                hash_update($hash, $chunk);
            }

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }
}
