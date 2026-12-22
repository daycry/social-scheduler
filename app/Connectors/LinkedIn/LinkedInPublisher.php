<?php

namespace App\Connectors\LinkedIn;

use App\Connectors\Contracts\FirstCommenter;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Contracts\StatusPoller;
use App\Connectors\Data\PublishMedia;
use App\Connectors\Data\PublishRequest;
use App\Connectors\Data\PublishResult;
use App\Connectors\Exceptions\CommentNotAllowedException;
use App\Connectors\Exceptions\CommentSearchInconclusiveException;
use App\Connectors\Exceptions\PermanentPublishException;
use App\Connectors\Exceptions\ReconnectRequiredException;
use App\Connectors\Exceptions\TransientPublishException;
use App\Connectors\Exceptions\UnverifiablePublishException;
use App\Connectors\Network;
use App\Connectors\Support\MediaChunkReader;
use App\Connectors\Support\MediaFile;
use App\Connectors\Support\UploadPassBudget;
use App\Enums\ContentType;
use App\Models\SocialAccount;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * Publicacion en LinkedIn (T-18) con la Posts API (`POST /rest/posts`): texto, una imagen, varias imagenes (`multiImage`, 2 a 20) y video.
 * La media se SUBE desde el disco de la app (Images/Videos API: `initializeUpload` -> PUT -> [`finalizeUpload` en video]); LinkedIn no
 * descarga URL ajenas, asi que no hay fetch remoto de media. El autor es `meta.author_urn` (perfil o pagina). El id de la publicacion es
 * la cabecera `x-restli-id` (`urn:li:share:…` / `urn:li:ugcPost:…`).
 *
 * El video se sube por partes en una o varias pasadas de tiempo limitado (`UploadPassBudget`): mientras queden partes el destino esta
 * `procesando` con `progress.phase = uploading`, y `poll` sigue donde se quedo. Despues, otra pasada crea la publicacion.
 *
 * Idempotencia: los URN de la media subida se guardan en el acto (`PublishRequest::checkpoint`) y un reintento NO sube de nuevo;
 * `findPublished` busca entre las publicaciones del autor creadas desde `since` la del mismo archivo o, sin el, la del mismo texto. El primer comentario usa
 * `socialActions/{urn}/comments`.
 */
class LinkedInPublisher implements FirstCommenter, Publisher, StatusPoller
{
    /** Caracteres reservados del formato de texto de LinkedIn (`#` se deja: asi se crean los hashtags). */
    private const RESERVED = ['\\', '|', '{', '}', '@', '[', ']', '(', ')', '<', '>', '*', '_', '~'];

    /** Busqueda de lo ya publicado: publicaciones por pagina (100 es el maximo de LinkedIn) y paginas que se miran como mucho. */
    private const SEARCH_PAGE = 100;

    private const SEARCH_PAGES = 5;

    private const NO_READ_ACCESS = 'falta el permiso de lectura y un intento anterior pudo enviarla';

    /** Comentarios que se revisan al buscar el primer comentario propio. */
    private const COMMENTS_PAGE = 50;

    private readonly UploadPassBudget $pass;

    public function __construct(private readonly LinkedInClient $client = new LinkedInClient)
    {
        $this->pass = new UploadPassBudget(Network::LinkedIn, 10);
    }

    public function publish(SocialAccount $account, PublishRequest $request): PublishResult
    {
        $this->assertSupported($request);
        $token = (string) $account->access_token;
        if ($token === '') {
            throw new ReconnectRequiredException('La cuenta de LinkedIn no tiene token: reconecta la cuenta.');
        }
        $author = $this->author($account);

        $assets = (array) ($request->progress['assets'] ?? []);
        if ($request->type === ContentType::LinkedInVideo && $assets === []) {
            $progress = $this->uploadVideo($request, $author, $token);
            $assets = $progress['assets'] ?? [];
            // Si no queda tiempo para crear la publicacion, lo hace el siguiente sondeo.
            if ($assets === [] || ! $request->budget()->hasRoom()) {
                return PublishResult::processing($progress['assets'][0] ?? $progress['linkedin_upload']['video'], progress: $progress);
            }
        }

        [$content, $assets] = $this->content($request, $assets, $author, $token);
        $body = [
            'author' => $author,
            'commentary' => self::escape((string) $request->text),
            'visibility' => $this->visibility($account, $request),
            'distribution' => ['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []],
            'lifecycleState' => 'PUBLISHED',
            'isReshareDisabledByAuthor' => ($request->options['linkedin_disable_reshare'] ?? false) === true,
        ] + ($content !== null ? ['content' => $content] : []);

        // Un fallo de red puede dejarla creada sin que lo sepamos: `createOnce` lo anota, y un reintento que no pueda comprobarlo (perfil sin
        // `r_member_social`) no crea un duplicado a ciegas (ver `findPublished`).
        $response = $request->createOnce(['assets' => $assets], fn () => $this->client->api('POST', 'rest/posts', $token, $body));
        $urn = $response->header('x-restli-id') ?: (string) ($response->json('id') ?? '');
        if ($urn === '') {
            throw new PermanentPublishException('LinkedIn aceptó la publicación pero no devolvió su identificador.', 'sin_id');
        }

        $request->checkpoint($urn, ['assets' => $assets]);

        return PublishResult::published($urn, 'https://www.linkedin.com/feed/update/'.$urn.'/', ['visibility' => $body['visibility']]);
    }

    /** Continua la subida del video o, si ya esta cerrada, crea la publicacion. */
    public function poll(SocialAccount $account, PublishRequest $request): PublishResult
    {
        if (PublishResult::isUploadingState($request->reference, $request->progress)) {
            $progress = $this->uploadVideo($request, $this->author($account), (string) $account->access_token);

            // La publicacion la crea la pasada siguiente: asi el plazo de procesado empieza cuando termina la subida.
            return PublishResult::processing($progress['assets'][0] ?? $progress['linkedin_upload']['video'], progress: $progress);
        }

        return $this->findPublished($account, $request) ?? $this->publish($account, $request);
    }

    public function findPublished(SocialAccount $account, PublishRequest $request): ?PublishResult
    {
        $this->assertSupported($request);
        $author = $this->author($account);
        if (($created = $this->created($request)) !== null) {
            return $created;
        }
        // Sin un envio anterior no se busca: otra publicacion con el mismo texto pasaria por esta, que no saldria nunca.
        if (! $request->mayHaveCreated()) {
            return null;
        }
        // Listar las publicaciones del autor exige `r_member_social` (perfil) o `r_organization_social` (pagina). Sin el permiso NO se busca.
        if (! self::canRead($account)) {
            $this->unverifiable(self::NO_READ_ACCESS);
        }

        $since = $request->since?->getTimestamp();
        $alike = false;
        for ($page = 0; $page < self::SEARCH_PAGES; $page++) {
            if ($page > 0 && ! $request->budget()->hasRoom()) {
                throw new TransientPublishException('Sin tiempo para terminar de buscar la publicación en LinkedIn en este intento; se reintentará.', 'sin_tiempo');
            }
            $response = $this->recent($account, $author, $page * self::SEARCH_PAGE);
            $posts = (array) ($response->json('elements') ?? []);
            $created = null;
            foreach ($posts as $post) {
                $created = isset($post['createdAt']) ? (int) floor(((int) $post['createdAt']) / 1000) : null;
                if (($post['author'] ?? null) !== $author || empty($post['id']) || ($since !== null && ($created === null || $created < $since))) {
                    continue;
                }
                $same = $this->isSame($request, $post);
                if ($same === false || $request->isTaken((string) $post['id'])) {
                    continue;
                }
                if ($same) {
                    return PublishResult::published((string) $post['id'], 'https://www.linkedin.com/feed/update/'.$post['id'].'/');
                }
                $alike = true;
            }

            // Van de mas nueva a mas antigua. Una pagina puede traer menos de las pedidas sin ser la ultima: lo dice el enlace a la siguiente.
            $more = count($posts) >= self::SEARCH_PAGE || in_array('next', array_column((array) ($response->json('paging.links') ?? []), 'rel'), true);
            if (! $more || ($since !== null && $created !== null && $created < $since)) {
                if ($alike) {
                    $this->unverifiable('hay otra publicación sin texto y LinkedIn no dice qué archivo lleva');
                }

                return null;
            }
        }

        $this->unverifiable('hay demasiadas publicaciones posteriores al envío');
    }

    /** Una pagina de publicaciones del autor, de mas nueva a mas antigua. */
    private function recent(SocialAccount $account, string $author, int $start): Response
    {
        try {
            return $this->client->api('GET', 'rest/posts', (string) $account->access_token, query: [
                'author' => $author, 'q' => 'author', 'start' => $start, 'count' => self::SEARCH_PAGE, 'sortBy' => 'CREATED',
            ], headers: ['X-RestLi-Method' => 'FINDER'], read: true);
        } catch (PermanentPublishException $e) {
            // Un 403 de la busqueda NO es un fallo de la publicacion: es «no verificable» (no se publica a ciegas ni se falla para siempre).
            if ($e->errorCode === 'permisos') {
                $this->unverifiable(self::NO_READ_ACCESS);
            }
            throw $e;
        }
    }

    /**
     * ¿Es la publicacion que se envio? El archivo subido la identifica; si la red no lo devuelve, decide el texto. `null` = no hay con que saberlo.
     *
     * @param  array<string, mixed>  $post
     */
    private function isSame(PublishRequest $request, array $post): ?bool
    {
        $sent = (array) ($request->progress['assets'] ?? []);
        $media = array_filter([$post['content']['media']['id'] ?? null, ...array_column((array) ($post['content']['multiImage']['images'] ?? []), 'id')]);
        if ($media !== [] && ($sent !== [] || $request->type === ContentType::LinkedInText)) {
            return array_intersect($media, $sent) !== [];
        }
        $text = (string) $request->text;

        return self::plain((string) ($post['commentary'] ?? '')) !== $text ? false : ($text !== '' ? true : null);
    }

    /** Un id ya guardado (la creacion respondio pero el job no llego a cerrarse) es la prueba mas fiable y no necesita permisos de lectura. */
    private function created(PublishRequest $request): ?PublishResult
    {
        return $request->reference !== null && preg_match('/^urn:li:(share|ugcPost):\d+$/D', $request->reference)
            ? PublishResult::published($request->reference, 'https://www.linkedin.com/feed/update/'.$request->reference.'/')
            : null;
    }

    /**
     * ¿Puede esta cuenta dejar y localizar el primer comentario? En una pagina si; en un perfil solo con `r_member_social` (sin el no se puede
     * comprobar si ya existe, y un reintento duplicaria el comentario). La UI desactiva el campo con `commentNote`.
     */
    public static function canComment(SocialAccount $account): bool
    {
        return self::canRead($account);
    }

    public static function commentNote(SocialAccount $account): ?string
    {
        return self::canComment($account) ? null : 'El primer comentario en un perfil personal de LinkedIn necesita el permiso r_member_social, que LinkedIn concede solo a apps aprobadas. Sin él no se puede evitar un comentario duplicado en un reintento, así que está desactivado.';
    }

    /** ¿Tiene la cuenta permiso para leer sus publicaciones y comentarios? Paginas: Community Management; perfil: `r_member_social`. */
    public static function canRead(SocialAccount $account): bool
    {
        if (($account->meta['kind'] ?? 'profile') === 'page') {
            return true;
        }

        return in_array('r_member_social', (array) $account->scopes, true);
    }

    /** Un intento anterior pudo enviarla y no hay forma de comprobarlo: se falla con un mensaje claro en vez de duplicar. */
    private function unverifiable(string $reason): never
    {
        throw new UnverifiablePublishException('LinkedIn', $reason);
    }

    public function comment(SocialAccount $account, string $externalId, string $text): string
    {
        if (! self::canComment($account)) {
            throw new CommentNotAllowedException((string) self::commentNote($account), 'permisos');
        }
        $response = $this->client->api('POST', 'rest/socialActions/'.rawurlencode($externalId).'/comments', (string) $account->access_token, [
            'actor' => $this->author($account),
            // El comentario va SIN el escape de los posts (`commentary` usa el formato «little text»; `message.text` de socialActions es texto plano).
            // ⚠️ A confirmar en el smoke real: si LinkedIn interpretara los reservados, habria que escapar aqui tambien.
            'message' => ['text' => $text],
        ]);
        $id = (string) ($response->json('commentUrn') ?? $response->json('id') ?? $response->header('x-restli-id'));
        if ($id === '') {
            throw new CommentNotAllowedException('LinkedIn no devolvió el comentario creado.', 'no_admitido');
        }

        return $id;
    }

    public function findOwnComment(SocialAccount $account, string $externalId, string $text): ?string
    {
        if (! self::canComment($account)) {
            throw new CommentNotAllowedException((string) self::commentNote($account), 'permisos');
        }
        $response = $this->client->api('GET', 'rest/socialActions/'.rawurlencode($externalId).'/comments', (string) $account->access_token, query: ['count' => self::COMMENTS_PAGE], read: true);
        $author = $this->author($account);
        $elements = (array) ($response->json('elements') ?? []);
        foreach ($elements as $comment) {
            if (($comment['actor'] ?? null) === $author && (string) ($comment['message']['text'] ?? '') === $text) {
                return (string) ($comment['commentUrn'] ?? $comment['id'] ?? '') ?: null;
            }
        }
        // Una pagina llena sin coincidencia: puede haber mas comentarios y no se sabe si ya existe. No se crea otro a ciegas.
        if (count($elements) >= self::COMMENTS_PAGE) {
            throw new CommentSearchInconclusiveException('No se pudo comprobar si el comentario ya existe: la publicación tiene más de '.self::COMMENTS_PAGE.' comentarios. Comprueba en LinkedIn si ya está; si lo está, pulsa «Ya está publicado».', 'busqueda_inconclusa');
        }

        return null;
    }

    /** Escapa los caracteres reservados del texto (los enlaces y los `#hashtag` siguen funcionando). */
    public static function escape(string $text): string
    {
        $out = '';
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            $out .= in_array($char, self::RESERVED, true) ? '\\'.$char : $char;
        }

        return $out;
    }

    /** Lo contrario de `escape`: el texto tal como se escribio. LinkedIn devuelve cada etiqueta como `{hashtag|\#|tema}`. */
    private static function plain(string $commentary): string
    {
        return (string) preg_replace(['/\{hashtag\|\\\\?#\|([^{}|]+)\}/u', '/\\\\(.)/us'], ['#$1', '$1'], $commentary);
    }

    // ------------------------------------------------------------------ interno

    private function assertSupported(PublishRequest $request): void
    {
        if ($request->type->network()->value !== 'linkedin') {
            throw new PermanentPublishException('LinkedIn no puede publicar contenido de '.$request->type->network()->label().'.', 'tipo_no_admitido');
        }
        $max = (int) config('social.linkedin.text_max', 3000);
        if (mb_strlen((string) $request->text) > $max) {
            throw new PermanentPublishException("LinkedIn admite hasta $max caracteres por publicación.", 'texto_largo');
        }
    }

    private function author(SocialAccount $account): string
    {
        $author = (string) ($account->meta['author_urn'] ?? '');
        if (! preg_match('/^urn:li:(person|organization):[A-Za-z0-9_-]{1,40}$/D', $author)) {
            throw new PermanentPublishException('La cuenta de LinkedIn no tiene autor válido: reconecta la cuenta.', 'sin_autor');
        }

        return $author;
    }

    private function visibility(SocialAccount $account, PublishRequest $request): string
    {
        $wanted = (string) ($request->options['linkedin_visibility'] ?? 'PUBLIC');
        if ($wanted === 'CONNECTIONS' && ($account->meta['kind'] ?? 'profile') === 'page') {
            throw new PermanentPublishException('Las páginas de LinkedIn publican siempre en abierto.', 'visibilidad');
        }

        return in_array($wanted, LinkedInPostOptions::VISIBILITIES, true) ? $wanted : 'PUBLIC';
    }

    /** Sube la media (o reutiliza los URN ya subidos) y devuelve el bloque `content` de la publicacion. */
    private function content(PublishRequest $request, array $assets, string $author, string $token): array
    {
        if ($request->type === ContentType::LinkedInText) {
            return [null, []];
        }

        if (count($assets) !== count($request->media)) {
            $assets = [];
            foreach ($request->media as $media) {
                $assets[] = $this->uploadImage($media, $author, $token);
                $request->checkpoint(null, ['assets' => $assets]);
            }
        }

        if ($request->type === ContentType::LinkedInCarousel) {
            return [['multiImage' => ['images' => array_map(
                fn (string $urn, PublishMedia $m) => ['id' => $urn] + ($m->alt !== null && $m->alt !== '' ? ['altText' => $m->alt] : []),
                $assets, $request->media,
            )]], $assets];
        }

        $media = $request->media[0];

        return [['media' => ['id' => $assets[0]] + ($media->alt !== null && $media->alt !== '' && ! $media->isVideo() ? ['altText' => $media->alt] : [])], $assets];
    }

    private function uploadImage(PublishMedia $media, string $author, string $token): string
    {
        $bytes = MediaFile::bytes($media->disk, $media->path, 'La imagen no está disponible en el almacenamiento para subirla a LinkedIn.');
        $init = $this->client->api('POST', 'rest/images', $token, ['initializeUploadRequest' => ['owner' => $author]], ['action' => 'initializeUpload'])->json('value') ?? [];
        if (empty($init['uploadUrl']) || empty($init['image'])) {
            throw new PermanentPublishException('LinkedIn no devolvió dónde subir la imagen.', 'sin_subida');
        }
        $this->client->upload((string) $init['uploadUrl'], $bytes, $token);

        return (string) $init['image'];
    }

    /**
     * Sube el video hasta terminar o agotar la pasada. Cada parte aceptada se guarda en `progress.linkedin_upload`, asi que la siguiente pasada
     * (o un reintento) sigue por la primera que falta. Devuelve el progreso: con `assets` si la subida ya esta cerrada.
     *
     * @return array<string, mixed>
     */
    private function uploadVideo(PublishRequest $request, string $author, string $token): array
    {
        $media = $request->media[0];
        $this->pass->begin($request->budget()->startedAt);

        try {
            $reader = MediaChunkReader::for($media);
            $upload = $request->progress['linkedin_upload'] ?? null;
            if (! is_array($upload)) {
                $upload = $this->openVideo($request, $reader, $author, $token);
            } elseif ($upload['size'] !== $reader->size) {
                throw new PermanentPublishException('El vídeo cambió durante la subida a LinkedIn; reprograma la publicación.', 'media_invalida');
            } elseif ($upload['expires_at'] !== null && now()->timestamp >= $upload['expires_at']) {
                $upload = $this->reopenVideo($request, $reader, $author, $token, $upload);
            }

            return $this->uploadParts($request, $reader, $token, $upload);
        } finally {
            $this->pass->end();
        }
    }

    /** @return array<string, mixed> estado de la subida recien abierta, ya guardado */
    private function openVideo(PublishRequest $request, MediaChunkReader $reader, string $author, string $token, int $restarts = 0): array
    {
        // Portada propia del destino (T-34): `uploadThumbnail` devuelve `thumbnailUploadUrl`; sin portada LinkedIn genera la miniatura.
        $cover = $request->media[0]->cover;
        if ($cover !== null) {
            $this->coverBytes($cover); // si no se puede leer, se falla antes de abrir la subida
        }
        $init = $this->client->api('POST', 'rest/videos', $token, ['initializeUploadRequest' => [
            'owner' => $author, 'fileSizeBytes' => $reader->size, 'uploadCaptions' => false, 'uploadThumbnail' => $cover !== null,
        ]], ['action' => 'initializeUpload'])->json('value') ?? [];
        if (empty($init['video']) || empty($init['uploadInstructions']) || ($cover !== null && empty($init['thumbnailUploadUrl']))) {
            throw new PermanentPublishException('LinkedIn no devolvió dónde subir el video'.($cover !== null ? ' y su portada' : '').'.', 'sin_subida');
        }

        $upload = [
            'video' => (string) $init['video'],
            'token' => (string) ($init['uploadToken'] ?? ''),
            'size' => $reader->size,
            'expires_at' => isset($init['uploadUrlsExpireAt']) ? intdiv((int) $init['uploadUrlsExpireAt'], 1000) : null,
            'restarts' => $restarts,
            'cover_url' => $cover !== null ? (string) $init['thumbnailUploadUrl'] : null,
            'parts' => array_map(fn (array $p) => ['first' => (int) ($p['firstByte'] ?? 0), 'last' => (int) ($p['lastByte'] ?? 0), 'url' => (string) ($p['uploadUrl'] ?? '')], array_values((array) $init['uploadInstructions'])),
            'etags' => [],
        ];
        $this->saveUpload($request, $upload);

        return $upload;
    }

    /**
     * Las direcciones de subida han caducado: sin `finalizeUpload` LinkedIn no publica nada, asi que se abre otra subida desde cero, una sola vez.
     *
     * @param  array<string, mixed>  $upload
     * @return array<string, mixed>
     */
    private function reopenVideo(PublishRequest $request, MediaChunkReader $reader, string $author, string $token, array $upload): array
    {
        if ($upload['restarts'] >= 1) {
            throw new PermanentPublishException('La subida a LinkedIn caducó antes de terminar: reprograma la publicación.', 'subida_caducada');
        }
        Log::notice('linkedin.upload_urls_expired', ['target_id' => $request->targetId]);

        return $this->openVideo($request, $reader, $author, $token, $upload['restarts'] + 1);
    }

    /**
     * @param  array<string, mixed>  $upload
     * @return array<string, mixed>
     */
    private function uploadParts(PublishRequest $request, MediaChunkReader $reader, string $token, array $upload): array
    {
        $cap = (float) config('social.linkedin.upload_timeout', 60);

        if ($upload['cover_url'] !== null) {
            $cover = $request->media[0]->cover;
            if ($cover === null) {
                throw new PermanentPublishException('La portada cambió durante la subida a LinkedIn; reprograma la publicación.', 'media_invalida');
            }
            $this->client->upload($upload['cover_url'], $this->coverBytes($cover), $token, ['media-type-family' => 'STILLIMAGE'], $this->pass->callTimeout($cap));
            $upload['cover_url'] = null;
            $this->saveUpload($request, $upload);
        }

        // La primera parte de la pasada siempre se intenta: garantiza avance.
        for ($first = true; $upload['parts'] !== []; $first = false) {
            if (! $first && ! $this->pass->canStartChunk()) {
                return $this->uploading($upload);
            }

            $part = $upload['parts'][0];
            $length = $part['last'] - $part['first'] + 1;
            if ($length < 1 || $part['last'] >= $reader->size) {
                throw new PermanentPublishException('LinkedIn devolvió un reparto de partes de video inválido.', 'sin_subida');
            }
            $bytes = $reader->chunk($part['first'], $length, $this->pass->callTimeout($cap));
            if (strlen($bytes) !== $length) {
                throw new TransientPublishException('No se pudo leer el vídeo del almacenamiento.', 'lectura_media');
            }

            $etag = $this->client->upload($part['url'], $bytes, $token, timeout: $this->pass->callTimeout($cap));
            array_shift($upload['parts']);
            if ($etag !== null) {
                $upload['etags'][] = $etag;
            }
            $this->saveUpload($request, $upload);
        }

        // Cerrar la subida es otra llamada: si la pasada ya va justa, queda para la siguiente.
        if (! $first && $this->pass->budgetLeft() <= 0) {
            return $this->uploading($upload);
        }
        $this->closeUpload($request, $token, $upload);
        $progress = ['assets' => [$upload['video']]];
        $request->checkpoint($upload['video'], $progress);

        return $progress;
    }

    /**
     * Cierra la subida. LinkedIn rechaza cerrarla dos veces: si un intento anterior pudo cerrarla y perder la respuesta, manda el estado del video.
     *
     * @param  array<string, mixed>  $upload
     */
    private function closeUpload(PublishRequest $request, string $token, array $upload): void
    {
        $tried = isset($upload['finalizing']);
        if (! $tried) {
            $this->saveUpload($request, $upload + ['finalizing' => true]);
        }
        try {
            $this->client->api('POST', 'rest/videos', $token, ['finalizeUploadRequest' => [
                'video' => $upload['video'], 'uploadToken' => $upload['token'], 'uploadedPartIds' => $upload['etags'],
            ]], ['action' => 'finalizeUpload']);
        } catch (PermanentPublishException $e) {
            if (! $tried || ! $this->isUploaded($upload['video'], $token)) {
                throw $e;
            }
        }
    }

    private function isUploaded(string $video, string $token): bool
    {
        try {
            $status = $this->client->api('GET', 'rest/videos/'.rawurlencode($video), $token, read: true)->json('status');
        } catch (PermanentPublishException $e) {
            Log::notice('linkedin.video_status_failed', ['code' => $e->errorCode]);

            return false;
        }

        return in_array($status, ['PROCESSING', 'AVAILABLE'], true);
    }

    /** @param array<string, mixed> $upload */
    private function saveUpload(PublishRequest $request, array $upload): void
    {
        $request->checkpoint($upload['video'], $this->uploading($upload));
    }

    /**
     * @param  array<string, mixed>  $upload
     * @return array<string, mixed>
     */
    private function uploading(array $upload): array
    {
        return ['phase' => 'uploading', 'linkedin_upload' => $upload];
    }

    private function coverBytes(PublishMedia $cover): string
    {
        return MediaFile::bytes($cover->disk, $cover->path, 'La portada no está disponible en el almacenamiento para subirla a LinkedIn.');
    }
}
