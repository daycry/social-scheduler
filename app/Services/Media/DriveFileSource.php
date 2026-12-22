<?php

namespace App\Services\Media;

use App\Services\SafeRemoteFetcher;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/**
 * Descarga de un fichero de Google Drive (C-04b) con el token OAuth del usuario (`drive.file`). Comparte el pipeline de la URL
 * (`UrlSource`: `UrlGuard`, IP fijada, `Range`, pasadas), con tres diferencias:
 *  - la URL la construye ESTA clase con el `fileId` validado: host fijo `www.googleapis.com`, `files.get?alt=media`;
 *  - el token `Authorization: Bearer` solo se envia a ese host y por HTTPS/443; una redireccion (p. ej. a `*.googleusercontent.com`) a
 *    cualquier otro destino se rechaza ANTES de hacer la peticion, asi el token nunca sale hacia otro host;
 *  - un 401/403/404 significa «token caducado o fichero que ya no se puede leer»: «Vuelve a elegir el fichero en Drive».
 */
class DriveFileSource extends UrlSource
{
    public const HOST = 'www.googleapis.com';

    public const TOKENINFO_URL = 'https://oauth2.googleapis.com/tokeninfo';

    public const SCOPE = 'https://www.googleapis.com/auth/drive.file';

    public const EXPIRED = 'El acceso a Google Drive ha caducado o el fichero ya no está disponible. Vuelve a elegir el fichero en Drive.';

    /** `reason` de los 403 de cuota de Drive: son TRANSITORIOS (se reintentan), a diferencia de un 403 de permisos. */
    private const RATE_LIMIT_REASONS = ['userRateLimitExceeded', 'rateLimitExceeded'];

    public const RATE_LIMITED = 'Google Drive está limitando las peticiones; inténtalo de nuevo en unos minutos.';

    /** Ultimo 4xx permanente que fabrico `statusMessage()` en una descarga: permite distinguir un 403 de cuota de uno de permisos. */
    private ?int $failedStatus = null;

    public function __construct(SafeRemoteFetcher $fetcher, private readonly string $fileId, #[\SensitiveParameter] private readonly string $token)
    {
        if (! self::validFileId($fileId)) {
            throw new InvalidArgumentException('El identificador del fichero de Drive no es válido.');
        }

        if (trim($token) === '' || strlen($token) > 4096 || preg_match('/[\x00-\x20\x7f]/', $token)) {
            throw new InvalidArgumentException(self::EXPIRED);
        }

        parent::__construct($fetcher, 'https://'.self::HOST.'/drive/v3/files/'.$fileId.'?alt=media');
    }

    /** El Picker solo cuenta como disponible con clave, app id (con `drive.file` lo exige `setAppId`) y client id (el `aud` del token). */
    public static function pickerConfigured(): bool
    {
        return self::pickerConfig() !== null;
    }

    /**
     * Lo que el navegador necesita para abrir el Picker, o null si falta algo. La clave es publica por diseno (se restringe por dominio en
     * Google Cloud); el token de Drive nunca pasa por aqui.
     *
     * @return array{api_key: string, app_id: string, client_id: string}|null
     */
    public static function pickerConfig(): ?array
    {
        $config = ['api_key' => config('services.google.picker_api_key'), 'app_id' => config('services.google.picker_app_id'), 'client_id' => config('services.google.client_id')];

        return count(array_filter($config, 'filled')) === 3 ? $config : null;
    }

    public static function validFileId(string $fileId): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{1,128}$/', $fileId);
    }

    public function name(): string
    {
        return 'drive-'.$this->fileId;
    }

    /** Solo el `fileId`: la URL de descarga no lleva secretos, pero el `fileId` es lo util para localizar el origen. */
    public function reference(): string
    {
        return $this->fileId;
    }

    /**
     * Comprueba el token con `tokeninfo` (`aud` = nuestro client id y scope `drive.file`) y pide los metadatos del fichero. El token va en
     * el cuerpo de un POST (no en la URL) y nunca se registra.
     *
     * @return array{name: string, mime: string, size: ?int}
     *
     * @throws InvalidArgumentException con un mensaje para el usuario si algo no vale.
     */
    public function inspect(): array
    {
        $this->verifyToken();

        try {
            $res = Http::withoutRedirecting()->timeout(15)->withToken($this->token)->acceptJson()
                ->get('https://'.self::HOST.'/drive/v3/files/'.$this->fileId, ['fields' => 'name,mimeType,size']);
        } catch (ConnectionException) {
            throw new InvalidArgumentException('No se pudo contactar con Google Drive; inténtalo de nuevo.');
        }

        if (self::isRateLimit($res)) {
            throw new InvalidArgumentException(self::RATE_LIMITED);
        }

        if (in_array($res->status(), [401, 403, 404], true)) {
            throw new InvalidArgumentException(self::EXPIRED);
        }

        if (! $res->successful()) {
            throw new InvalidArgumentException('Google Drive no pudo leer el fichero; inténtalo de nuevo.');
        }

        $mime = strtolower((string) $res->json('mimeType'));

        if ($mime === '' || ! in_array($mime, array_merge(...array_values((array) config('media.allowed_mimes'))), true)) {
            throw new InvalidArgumentException('Tipo de archivo no admitido. Usa JPG, PNG, WebP, MP4 o MOV.');
        }

        $size = $res->json('size');

        return [
            'name' => (string) ($res->json('name') ?: $this->name()),
            'mime' => $mime,
            'size' => is_numeric($size) ? (int) $size : null,
        ];
    }

    /** Un 403/429 de Drive por limite de cuota (`userRateLimitExceeded`/`rateLimitExceeded`), no por permisos. */
    public static function isRateLimit(Response $res): bool
    {
        if (! in_array($res->status(), [403, 429], true)) {
            return false;
        }

        foreach ((array) $res->json('error.errors', []) as $error) {
            if (in_array($error['reason'] ?? null, self::RATE_LIMIT_REASONS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * El 403 de la DESCARGA llega en `on_headers`, sin cuerpo que mirar: si fue un 403, se consulta una vez mas el fichero (misma cuota)
     * para ver el motivo. Una cuota agotada es transitoria (el job reintenta con espera); unos permisos perdidos siguen siendo permanentes.
     */
    public function fetch($sink, int $offset, ?string $validator, Closure $policy, int $cap, float $deadline, ?int $knownTotal = null): RemotePass
    {
        $this->failedStatus = null;

        try {
            return parent::fetch($sink, $offset, $validator, $policy, $cap, $deadline, $knownTotal);
        } catch (ImportFailedException $e) {
            if ($this->failedStatus === 403 && $this->quotaExhausted()) {
                throw new RuntimeException('Google Drive limitó las peticiones (cuota); se reintentará.');
            }

            throw $e;
        }
    }

    private function quotaExhausted(): bool
    {
        try {
            return self::isRateLimit(Http::withoutRedirecting()->timeout(15)->withToken($this->token)->acceptJson()
                ->get('https://'.self::HOST.'/drive/v3/files/'.$this->fileId, ['fields' => 'id']));
        } catch (ConnectionException) {
            return false;
        }
    }

    private function verifyToken(): void
    {
        $clientId = (string) config('services.google.client_id');

        try {
            $res = Http::withoutRedirecting()->timeout(15)->acceptJson()->asForm()->post(self::TOKENINFO_URL, ['access_token' => $this->token]);
        } catch (ConnectionException) {
            throw new InvalidArgumentException('No se pudo contactar con Google; inténtalo de nuevo.');
        }

        if ($res->serverError()) {
            throw new InvalidArgumentException('No se pudo contactar con Google; inténtalo de nuevo.');
        }

        $scopes = preg_split('/\s+/', trim((string) $res->json('scope'))) ?: [];

        if (! $res->successful() || $clientId === '' || ! hash_equals($clientId, (string) $res->json('aud')) || ! in_array(self::SCOPE, $scopes, true)) {
            throw new InvalidArgumentException(self::EXPIRED);
        }
    }

    protected function headersFor(ValidatedUrl $v, array $headers): array
    {
        $this->assertAllowed($v);

        return $headers + ['Authorization' => 'Bearer '.$this->token];
    }

    protected function assertAllowed(ValidatedUrl $v): void
    {
        if ($v->host !== self::HOST || $v->scheme !== 'https' || $v->port !== 443) {
            throw new UnsafeUrlException('Google Drive redirigió la descarga a otro servidor. Vuelve a elegir el fichero en Drive.');
        }
    }

    protected function statusMessage(int $status): ?string
    {
        $this->failedStatus = $status;

        return in_array($status, [401, 403, 404], true) ? self::EXPIRED : null;
    }
}
