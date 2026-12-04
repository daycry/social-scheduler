<?php

namespace App\Services\Canva;

use App\Models\Brand;
use App\Models\Canva\CanvaConnection;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Disenos de Canva del usuario (T-16): listar y buscar, crear con el tamaño de un formato social y enlaces explicitos «Abrir en Canva».
 * El estado de retorno es un token aleatorio de longitud fija vinculado al usuario, la marca y el diseño.
 */
class CanvaDesigns
{
    /** Formatos sociales para «Crear en Canva» (mismas medidas que los formatos del estudio). */
    public const FORMATS = [
        'square' => ['label' => 'Publicación cuadrada', 'width' => 1080, 'height' => 1080],
        'portrait' => ['label' => 'Instagram vertical', 'width' => 1080, 'height' => 1350],
        'story' => ['label' => 'Historia / Reel', 'width' => 1080, 'height' => 1920],
        'landscape' => ['label' => 'Presentación / vídeo', 'width' => 1920, 'height' => 1080],
        'facebook' => ['label' => 'Publicación de Facebook', 'width' => 1200, 'height' => 630],
        'pinterest' => ['label' => 'Pin de Pinterest', 'width' => 1000, 'height' => 1500],
    ];

    private const STATE_LENGTH = 48;

    private const STATE_TTL_DAYS = 3;

    public function __construct(private readonly CanvaClient $client, private readonly CanvaConnections $connections, private readonly CanvaJwks $jwks) {}

    /** @return array{items: list<array<string, mixed>>, continuation: ?string} */
    public function list(User $user, Brand $brand, CanvaConnection $connection, ?string $query, ?string $continuation): array
    {
        $query = $query !== null ? trim(mb_substr($query, 0, 255)) : null;
        $continuation = $continuation !== null ? mb_substr($continuation, 0, 500) : null;
        $page = $this->client->designs($this->connections->accessToken($connection), $query ?: null, $continuation);

        return ['items' => array_values(array_filter(array_map(fn (array $d) => $this->present($user, $brand, $d), $page['items']))), 'continuation' => $page['continuation']];
    }

    /** @return array<string, mixed> */
    public function create(User $user, Brand $brand, CanvaConnection $connection, string $format, ?string $title): array
    {
        $size = self::FORMATS[$format] ?? null;
        if ($size === null) {
            throw new CanvaException('Elige un formato de la lista.', 422, 'bad_format');
        }
        if (! CanvaCapabilities::allows('create', [], (array) $connection->scopes)) {
            throw new CanvaException((string) CanvaCapabilities::reason('create', [], (array) $connection->scopes), 403, 'scope_missing');
        }
        $title = Str::limit(trim((string) $title) !== '' ? trim((string) $title) : $brand->name.' · '.$size['label'], 255, '');
        $design = $this->client->createDesign($this->connections->accessToken($connection), $size['width'], $size['height'], $title);
        $presented = $this->present($user, $brand, $design);
        if ($presented === null) {
            throw new CanvaException('Canva no devolvió el diseño creado. Inténtalo de nuevo.', 502, 'bad_response');
        }

        return $presented;
    }

    /** Un diseño por id (enlace de edicion fresco: los de Canva son temporales). @return array<string, mixed> */
    public function get(User $user, Brand $brand, CanvaConnection $connection, string $designId): array
    {
        $design = $this->client->design($this->connections->accessToken($connection), self::validDesignId($designId));
        $presented = $this->present($user, $brand, $design);
        if ($presented === null) {
            throw new CanvaException('Canva no encuentra ese diseño.', 404, 'not_found');
        }

        return $presented;
    }

    /**
     * Presenta un diseño de la API de Canva con solo lo que la interfaz necesita. Los enlaces solo se aceptan si son https de canva.com.
     *
     * @param  array<string, mixed>  $design
     * @return array<string, mixed>|null
     */
    public function present(User $user, Brand $brand, array $design): ?array
    {
        $id = $design['id'] ?? null;
        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]{4,40}$/', $id)) {
            return null;
        }
        $thumb = $design['thumbnail']['url'] ?? null;
        $edit = self::canvaUrl($design['urls']['edit_url'] ?? null);

        return [
            'id' => $id,
            'title' => Str::limit((string) ($design['title'] ?? 'Sin título'), 255, ''),
            'thumbnail' => is_string($thumb) && str_starts_with($thumb, 'https://') ? $thumb : null,
            'width' => isset($design['thumbnail']['width']) ? (int) $design['thumbnail']['width'] : null,
            'height' => isset($design['thumbnail']['height']) ? (int) $design['thumbnail']['height'] : null,
            'updated_at' => isset($design['updated_at']) ? (int) $design['updated_at'] : null,
            // Enlace externo EXPLICITO: la interfaz lo abre en una pestaña nueva con rel=noopener. Lleva el correlation_state de retorno.
            'open_url' => $edit !== null ? $edit.(str_contains($edit, '?') ? '&' : '?').'correlation_state='.rawurlencode($this->issueReturnState($user, $brand, $id)) : null,
            'view_url' => self::canvaUrl($design['urls']['view_url'] ?? null),
        ];
    }

    /** Enlace permanente al diseño (para el «Origen: Canva» de un recurso importado). */
    public static function designLink(string $designId): string
    {
        return 'https://www.canva.com/design/'.rawurlencode($designId).'/edit';
    }

    public static function validDesignId(string $designId): string
    {
        if (! preg_match('/^[A-Za-z0-9_-]{4,40}$/', $designId)) {
            throw new CanvaException('El identificador del diseño no es válido.', 422, 'bad_design');
        }

        return $designId;
    }

    public function issueReturnState(User $user, Brand $brand, string $designId): string
    {
        $state = Str::random(self::STATE_LENGTH);
        Cache::put('canva-return:'.$state, [$user->uuid, $brand->uuid, $designId], now()->addDays(self::STATE_TTL_DAYS));

        return $state;
    }

    /** @return array{brand: Brand, design_id: string}|null */
    public function resolveReturn(User $user, string $jwt): ?array
    {
        $claims = $this->jwks->verify($jwt);
        $state = $claims['correlation_state'] ?? null;
        if (($claims['type'] ?? null) !== 'rti' || ! is_string($state)
            || strlen($state) !== self::STATE_LENGTH || ! ctype_alnum($state)) {
            return null;
        }

        $context = Cache::get('canva-return:'.$state);
        if ($context === null || $context[0] !== $user->uuid) {
            return null;
        }
        [, $brandUuid, $designId] = $context;
        if (isset($claims['design_id']) && $claims['design_id'] !== $designId) {
            return null;
        }
        $brand = Brand::ownedBy($user->id)->where('uuid', $brandUuid)->first();

        return $brand === null ? null : ['brand' => $brand, 'design_id' => $designId];
    }

    public static function canvaUrl(mixed $url): ?string
    {
        if (! is_string($url) || strlen($url) > 2000) {
            return null;
        }
        $p = parse_url($url);

        return ($p['scheme'] ?? '') === 'https' && preg_match('/(^|\.)canva\.com$/i', (string) ($p['host'] ?? '')) && ! isset($p['user'], $p['pass']) ? $url : null;
    }
}
