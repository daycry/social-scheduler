<?php

namespace App\Connectors\Pinterest;

use App\Connectors\Contracts\Publisher;
use App\Connectors\Contracts\StatusPoller;
use App\Connectors\Data\PublishMedia;
use App\Connectors\Data\PublishRequest;
use App\Connectors\Data\PublishResult;
use App\Connectors\Exceptions\PermanentPublishException;
use App\Connectors\Exceptions\ReconnectRequiredException;
use App\Connectors\Exceptions\TransientPublishException;
use App\Connectors\Exceptions\UnverifiablePublishException;
use App\Connectors\Support\MediaFile;
use App\Connectors\Support\StepBudget;
use App\Enums\ContentType;
use App\Models\SocialAccount;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Publicacion de pines en Pinterest (T-18, `POST /v5/pins`). Imagen (`image_url`: Pinterest descarga la URL temporal firmada de la app),
 * carrusel de 2 a 5 imagenes (`multiple_image_urls`) y video: se registra (`POST /v5/media`), se sube a la URL prefirmada, y el pin se crea
 * cuando `GET /v5/media/{id}` dice `succeeded` (el destino queda `procesando` con el `media_id` como referencia y lo cierra `poll`).
 * El tablero (`pinterest_board_id`) es obligatorio; titulo, enlace y alt son opcionales; la portada del video va como `cover_image_url`.
 * Si un intento anterior pudo crear el pin, se busca entre los del usuario desde la fecha del envio antes de repetirlo.
 */
class PinterestPublisher implements Publisher, StatusPoller
{
    /** Busqueda de lo ya publicado: pines por pagina y paginas que se miran como mucho. */
    private const SEARCH_PAGE = 100;

    private const SEARCH_PAGES = 5;

    /** Registros de media por destino (el primero + un re-registro si la URL caduca o se rechaza). */
    private const MAX_REGISTRATIONS = 2;

    public function __construct(private readonly PinterestClient $client = new PinterestClient) {}

    public function publish(SocialAccount $account, PublishRequest $request): PublishResult
    {
        // El reloj del presupuesto del paso arranca YA (antes de `exists`/`size` del disco y del registro), no en la primera llamada de red.
        $budget = $request->budget();
        $this->assertSupported($request);
        $token = $this->token($account);

        if ($request->type !== ContentType::PinterestVideo) {
            return $this->createPin($token, $request, $this->mediaSource($request));
        }

        $media = $request->media[0];
        $max = (int) config('media_specs.types.pinterest_video.video.max_bytes');
        // Un video programado antes de bajar el tope: fallo permanente y claro, no un reintento que registre medias.
        if ($max > 0 && (int) $media->size > $max) {
            throw $this->tooBig($max);
        }
        if ($media->disk === null || $media->path === null || ! Storage::disk($media->disk)->exists($media->path)) {
            throw new PermanentPublishException('El video no está disponible en el almacenamiento para subirlo a Pinterest.', MediaFile::UNREADABLE);
        }
        $disk = Storage::disk($media->disk);
        $size = (int) $disk->size($media->path);
        if ($max > 0 && $size > $max) {
            throw $this->tooBig($max);
        }

        try {
            $mediaId = $this->registerAndUpload($request, $token, $media, $disk, $size, $budget);
        } catch (PermanentPublishException $e) {
            // La URL prefirmada la quita `PublishOutcomes::failed` (por cualquier camino de fallo); el contador de registros se conserva.
            throw $e;
        }

        // Subida hecha: la URL prefirmada ya no se necesita y se vacia del progreso (es una credencial temporal).
        return PublishResult::processing($mediaId, ['media_status' => 'registered'], []);
    }

    public function poll(SocialAccount $account, PublishRequest $request): PublishResult
    {
        $this->assertSupported($request);
        if ($request->reference === null || ! preg_match('/^\d{1,30}$/D', $request->reference)) {
            throw new PermanentPublishException('Falta la referencia del video de Pinterest.', 'sin_referencia');
        }
        $token = $this->token($account);

        $status = $this->client->api('GET', 'v5/media/'.$request->reference, $token)->json() ?? [];
        $state = strtolower((string) ($status['status'] ?? ''));
        if ($state === 'failed') {
            throw new PermanentPublishException('Pinterest no pudo procesar el video ('.mb_substr((string) ($status['failure_code'] ?? 'desconocido'), 0, 80).').', 'video_fallido');
        }
        if ($state !== 'succeeded') {
            return PublishResult::processing($request->reference, ['media_status' => $state]);
        }

        // El pin pudo crearse en un intento anterior cuya respuesta se perdio. Sin ese intento no se busca: otro pin igual pasaria por este.
        if (($existing = $this->findPublished($account, $request)) !== null) {
            return $existing;
        }

        return $this->createPin($token, $request, ['source_type' => 'video_id', 'media_id' => $request->reference]
            + ($request->media[0]->cover !== null ? ['cover_image_url' => $request->media[0]->cover->url] : ['cover_image_key_frame_time' => 0]));
    }

    public function findPublished(SocialAccount $account, PublishRequest $request): ?PublishResult
    {
        $request->budget(); // el reloj del paso arranca antes que esta llamada de red (el job la hace antes de `publish`)
        $this->assertSupported($request);
        // Sin un envio anterior no se busca: otro pin con el mismo texto pasaria por este, que no saldria nunca.
        if (! $request->mayHaveCreated()) {
            return null;
        }
        $token = $this->token($account);
        $since = $request->since?->getTimestamp();
        $bookmark = null;
        $alike = false;
        for ($page = 0; $page < self::SEARCH_PAGES; $page++) {
            if ($page > 0 && ! $request->budget()->hasRoom()) {
                throw new TransientPublishException('Sin tiempo para terminar de buscar el pin en Pinterest en este intento; se reintentará.', 'sin_tiempo');
            }
            $response = $this->client->api('GET', 'v5/pins', $token, query: ['page_size' => self::SEARCH_PAGE] + ($bookmark !== null ? ['bookmark' => $bookmark] : []), read: true);
            $pins = array_values((array) ($response->json('items') ?? []));
            $dates = array_map(fn (array $pin): int => (int) strtotime((string) ($pin['created_at'] ?? '')), $pins);
            foreach ($pins as $i => $pin) {
                if (($since !== null && $dates[$i] < $since) || empty($pin['id']) || ! $this->isSame($request, $pin) || $request->isTaken((string) $pin['id'])) {
                    continue;
                }
                if ((string) ($pin['title'] ?? '').($pin['description'] ?? '') !== '') {
                    return PublishResult::published((string) $pin['id'], 'https://www.pinterest.com/pin/'.$pin['id'].'/');
                }
                $alike = true; // sin titulo ni descripcion no hay con que saber si es este
            }

            $bookmark = $response->json('bookmark') ?: null;
            // Pinterest no documenta el orden: la fecha del envio solo cierra la busqueda si la pagina va de mas nuevo a mas antiguo.
            $reached = $since !== null && $pins !== [] && end($dates) > 0 && end($dates) < $since && $dates[0] >= end($dates);
            if ($bookmark === null || $reached) {
                if ($alike) {
                    throw new UnverifiablePublishException('Pinterest', 'hay otro pin sin título ni descripción en el mismo tablero');
                }

                return null;
            }
        }

        throw new UnverifiablePublishException('Pinterest', 'hay demasiados pines posteriores al envío');
    }

    /** @param  array<string, mixed>  $pin */
    private function isSame(PublishRequest $request, array $pin): bool
    {
        return (string) ($pin['board_id'] ?? '') === (string) ($request->options['pinterest_board_id'] ?? '')
            && (string) ($pin['title'] ?? '') === (string) PinterestPostOptions::title($request->options, $request->text)
            && (string) ($pin['description'] ?? '') === (string) $request->text;
    }

    // ------------------------------------------------------------------ interno

    /** Registros de media ya hechos para este destino: persiste en `progress` (sobrevive a reintentos, cuota y reconexion). */
    private function registrations(PublishRequest $request): int
    {
        return (int) ($request->progress['pinterest_registrations'] ?? 0);
    }

    /** @return array<string, int> */
    private function registrationsProgress(PublishRequest $request): array
    {
        return ['pinterest_registrations' => $this->registrations($request)];
    }

    private function tooBig(int $max): PermanentPublishException
    {
        return new PermanentPublishException('El video supera '.intdiv($max, 1024 * 1024).' MB para Pinterest.', 'video_grande');
    }

    /**
     * Registra el media (`POST /v5/media`) y sube el video a su URL prefirmada. Un reintento reutiliza la URL guardada en el progreso
     * mientras no haya caducado (`upload_url_ttl_minutes`); si caduco, o Pinterest/S3 la rechaza (400/403/404/410), se registra de nuevo UNA vez.
     */
    private function registerAndUpload(PublishRequest $request, string $token, PublishMedia $media, Filesystem $disk, int $size, StepBudget $budget): string
    {
        $saved = $request->progress['pinterest_upload'] ?? null;
        $usable = $request->reference !== null && preg_match('/^\d{1,30}$/D', $request->reference) && is_array($saved) && ! empty($saved['url'])
            && now()->timestamp - (int) ($saved['issued_at'] ?? 0) < (int) config('social.pinterest.upload_url_ttl_minutes', 20) * 60;

        if ($usable) {
            try {
                $this->upload($media, $disk, $size, $budget, (string) $saved['url'], (array) ($saved['parameters'] ?? []));

                return (string) $request->reference;
            } catch (PinterestUploadRejectedException $e) {
                Log::notice('pinterest.upload_url_rejected', ['target_id' => $request->targetId, 'status' => $e->status]);
                $request->checkpoint(null, $this->registrationsProgress($request)); // limpia la URL y conserva el contador
            }
        }

        // «Registrar de nuevo una sola vez» vale para toda la vida del destino, no solo para este job: maximo 2 registros.
        $registrations = $this->registrations($request);
        if ($registrations >= self::MAX_REGISTRATIONS) {
            throw new PermanentPublishException('Pinterest rechazó la subida del video varias veces: reprograma la publicación.', 'subida_rechazada');
        }

        // Registrar (hasta `http_timeout`) + subir (minimo `upload_min_seconds`) tienen que caber en el paso: si no, se reprograma limpio.
        $needed = (int) config('social.http_timeout', 15) + (int) config('social.pinterest.upload_min_seconds', 15);
        if ($budget->remaining() < $needed) {
            throw new TransientPublishException('Sin tiempo para subir el video a Pinterest en este intento; se reintentará.', 'sin_tiempo');
        }
        $registered = $this->client->api('POST', 'v5/media', $token, ['media_type' => 'video'])->json() ?? [];
        $budget->spent();
        if (empty($registered['media_id']) || empty($registered['upload_url'])) {
            throw new PermanentPublishException('Pinterest no devolvió dónde subir el video.', 'sin_subida');
        }
        $mediaId = (string) $registered['media_id'];
        $url = (string) $registered['upload_url'];
        $parameters = (array) ($registered['upload_parameters'] ?? []);
        // La URL prefirmada queda en el progreso (con su hora de emision) para que un reintento no registre otro media.
        $request->checkpoint($mediaId, ['pinterest_upload' => ['url' => $url, 'parameters' => $parameters, 'issued_at' => now()->timestamp], 'pinterest_registrations' => $registrations + 1]);

        try {
            $this->upload($media, $disk, $size, $budget, $url, $parameters);
        } catch (PinterestUploadRejectedException $e) {
            throw new PermanentPublishException('Pinterest rechazó la subida del video (HTTP '.$e->status.'): reprograma la publicación.', 'subida_rechazada');
        }

        return $mediaId;
    }

    private function upload(PublishMedia $media, Filesystem $disk, int $size, StepBudget $budget, string $url, array $parameters): void
    {
        $timeout = min((int) config('social.pinterest.upload_timeout', 100), (int) floor($budget->remaining()));
        if ($timeout < (int) config('social.pinterest.upload_min_seconds', 15)) {
            throw new TransientPublishException('Sin tiempo para subir el video a Pinterest en este intento; se reintentará.', 'sin_tiempo');
        }

        // En streaming: el video (hasta `media_specs.types.pinterest_video.video.max_bytes`) nunca se carga entero en memoria.
        $stream = $disk->readStream($media->path);
        if (! is_resource($stream)) {
            throw new PermanentPublishException('El video no está disponible en el almacenamiento para subirlo a Pinterest.', MediaFile::UNREADABLE);
        }
        try {
            $this->client->upload($url, $parameters, $stream, $media->mime, $size, $timeout);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /** @param array<string, mixed> $source */
    private function createPin(string $token, PublishRequest $request, array $source): PublishResult
    {
        $alt = $request->type === ContentType::PinterestPin ? ($request->media[0]->alt ?? null) : null;
        $body = array_filter([
            'board_id' => (string) $request->options['pinterest_board_id'],
            'title' => PinterestPostOptions::title($request->options, $request->text),
            'description' => ($request->text ?? '') !== '' ? $request->text : null,
            'link' => $request->options['pinterest_link'] ?? null,
            'alt_text' => $alt !== null && $alt !== '' ? $alt : null,
        ], fn ($v) => $v !== null) + ['media_source' => $source];

        $progress = array_intersect_key($request->progress, ['pinterest_registrations' => 1]);
        $pin = $request->createOnce($progress, fn () => $this->client->api('POST', 'v5/pins', $token, $body))->json() ?? [];
        if (empty($pin['id'])) {
            throw new PermanentPublishException('Pinterest aceptó el pin pero no devolvió su identificador.', 'sin_id');
        }

        return PublishResult::published((string) $pin['id'], 'https://www.pinterest.com/pin/'.$pin['id'].'/', progress: []);
    }

    /** @return array<string, mixed> */
    private function mediaSource(PublishRequest $request): array
    {
        if ($request->type === ContentType::PinterestCarousel) {
            return ['source_type' => 'multiple_image_urls', 'items' => array_map(fn ($m) => ['url' => $m->url], $request->media)];
        }

        return ['source_type' => 'image_url', 'url' => $request->media[0]->url];
    }

    private function assertSupported(PublishRequest $request): void
    {
        if ($request->type->network()->value !== 'pinterest') {
            throw new PermanentPublishException('Pinterest no puede publicar contenido de '.$request->type->network()->label().'.', 'tipo_no_admitido');
        }
        if (($errors = PinterestPostOptions::errors($request->options, $request->type)) !== []) {
            throw new PermanentPublishException($errors[0], 'opciones');
        }
        $max = (int) config('social.pinterest.description_max', 800);
        if (mb_strlen((string) $request->text) > $max) {
            throw new PermanentPublishException("Pinterest admite hasta $max caracteres en la descripción del pin.", 'texto_largo');
        }
        if ($request->media === []) {
            throw new PermanentPublishException('Un pin de Pinterest necesita imagen o video.', 'sin_media');
        }
    }

    private function token(SocialAccount $account): string
    {
        $token = (string) $account->access_token;
        if ($token === '') {
            throw new ReconnectRequiredException('La cuenta de Pinterest no tiene token: reconecta la cuenta.');
        }

        return $token;
    }
}
