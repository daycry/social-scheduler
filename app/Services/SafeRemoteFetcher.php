<?php

namespace App\Services;

use App\Services\Media\ImportFailedException;
use App\Services\Media\RangeIgnored;
use App\Services\Media\RemotePass;
use App\Services\Media\UnsafeUrlException;
use App\Services\Media\UrlGuard;
use App\Services\Media\ValidatedUrl;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/** Transporte compartido para descargas acotadas con validación de cada destino. */
class SafeRemoteFetcher
{
    /** 4xx que si se arreglan reintentando (el resto de 4xx es permanente). */
    private const TRANSIENT_4XX = [408, 425, 429];

    private const DEADLINE_EXCEEDED = 'Se agotó el tiempo de descarga; usa una URL de descarga directa e inténtalo de nuevo.';

    public function __construct(private readonly UrlGuard $guard) {}

    /** Comprueba el destino antes de encolar una descarga. Cada petición vuelve a validarlo. */
    public function validate(string $url): void
    {
        $this->guard->validate($url);
    }

    /**
     * Descarga un archivo completo. El llamante borra el temporal devuelto.
     *
     * @return array{path: string, name: string, mime: ?string, size: int}
     */
    public function fetch(string $url, int $maxBytes, float $deadline): array
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'safe-remote-'.Str::uuid();
        $sink = @fopen($path, 'x+b');
        if ($sink === false) {
            throw new ImportFailedException('No se pudo preparar la descarga temporal; inténtalo de nuevo.');
        }

        $result = null;
        try {
            $policy = static function (?string $mime, ?int $total) use ($maxBytes): int {
                if ($total !== null && $total > $maxBytes) {
                    throw new ImportFailedException('El fichero supera el tamaño máximo permitido.');
                }

                return $maxBytes;
            };
            try {
                $pass = $this->fetchPass($url, $sink, 0, null, $policy, $maxBytes, $deadline, strictDeadline: true);
            } catch (ConnectionException|ConnectException) {
                throw new ImportFailedException('No se pudo conectar con el servidor remoto o se agotó el tiempo de descarga; revisa la URL e inténtalo de nuevo.');
            } catch (ImportFailedException $e) {
                throw $e;
            } catch (RuntimeException) {
                throw new ImportFailedException('No se pudo descargar desde el servidor remoto; revisa que la URL sea pública e inténtalo de nuevo.');
            }

            if (microtime(true) >= $deadline) {
                throw new ImportFailedException(self::DEADLINE_EXCEEDED);
            }
            $range = array_change_key_case($pass->headers)['content-range'][0] ?? '';
            if (! $pass->complete || $pass->written === 0 || ($pass->total !== null && $pass->written !== $pass->total)
                || ($pass->status === 206 && ! preg_match('#^bytes 0-'.($pass->written - 1).'/'.$pass->written.'$#i', trim($range)))) {
                throw new ImportFailedException('El servidor no entregó el fichero completo dentro del tiempo disponible; usa una URL de descarga directa.');
            }

            return $result = ['path' => $path, 'name' => self::filename($url), 'mime' => $pass->mime, 'size' => $pass->written];
        } finally {
            fclose($sink);
            if ($result === null) {
                try {
                    unlink($path);
                } catch (Throwable $cleanup) {
                    report($cleanup);
                }
            }
        }
    }

    public static function passSeconds(): int
    {
        return max(1, (int) config('media.import_budget_seconds', 80) - (int) config('media.import_finalize_reserve_seconds', 10));
    }

    public static function filename(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $name = basename(rawurldecode($path));

        return $name !== '' && $name !== '/' ? $name : 'importado';
    }

    /** Descarga una pasada a un fichero abierto por el importador, que conserva su punto de reanudación. */
    public function fetchPass(
        string $url, $sink, int $offset, ?string $validator, Closure $policy, int $cap, float $deadline, ?int $knownTotal = null,
        ?Closure $headersFor = null, ?Closure $messageFor = null, bool $strictDeadline = false,
    ): RemotePass {
        $statusMessage = fn (int $status): string => ($messageFor === null ? null : $messageFor($status)) ?? "El servidor remoto respondió {$status}.";
        $meta = null;
        $headerError = null;
        $aborted = false;

        // Cabeceras de la respuesta: en el cliente real se leen antes del cuerpo (corta una descarga que no vale). Guzzle envuelve
        // lo que lance `on_headers` en una `RequestException` sin la causa, asi que se guarda aparte para recuperarla.
        $read = function (ResponseInterface $r) use (&$meta, &$cap, &$headerError, $offset, $policy, $statusMessage, $validator, $knownTotal): void {
            try {
                $meta = $this->readHeaders($r, $offset, $policy, $statusMessage, $validator, $knownTotal);
                $cap = $meta['cap'] ?? $cap;
            } catch (Throwable $e) {
                $headerError = $e;

                throw $e;
            }
        };

        // Tope de bytes y plazo DURANTE la descarga, con la opcion nativa `progress` de Guzzle (no con CURLOPT_PROGRESSFUNCTION,
        // que Guzzle 8 rechaza): devolver `true` corta la transferencia y lo ya escrito queda en el parcial.
        $progress = function (int $dlTotal, int $dlNow) use (&$cap, &$aborted, $offset, $deadline): bool {
            if ($dlNow > $cap - $offset || microtime(true) >= $deadline) {
                $aborted = true;

                return true;
            }

            return false;
        };

        $headers = ['Range' => "bytes=$offset-", 'Accept-Encoding' => 'identity', 'User-Agent' => 'SocialScheduler/1.0 (media-import)'];

        if ($offset > 0 && $validator !== null) {
            $headers['If-Range'] = $validator;
        }

        $response = null;

        try {
            if ($strictDeadline && microtime(true) >= $deadline) {
                throw new ImportFailedException(self::DEADLINE_EXCEEDED);
            }
            $response = $this->guard->follow($url, function (ValidatedUrl $v) use ($sink, $offset, $headers, $deadline, $strictDeadline, $read, $progress, $headersFor, &$meta, &$headerError, &$aborted) {
                $requestHeaders = $headersFor === null ? $headers : $headersFor($v, $headers);
                // Un salto anterior (redireccion, error) pudo dejar su cuerpo en el sink: se vuelve al punto de control.
                ftruncate($sink, $offset);
                fseek($sink, $offset);
                $meta = null;
                $headerError = null;
                $aborted = false;

                $remaining = $deadline - microtime(true);
                if ($strictDeadline && $remaining < 0.001) {
                    throw new ImportFailedException(self::DEADLINE_EXCEEDED);
                }
                $timeout = $strictDeadline ? $remaining : max(5.0, $remaining) + 5;

                return $this->guard->client($v)
                    ->withHeaders($requestHeaders)
                    ->withOptions([
                        'sink' => $sink,
                        'connect_timeout' => min(10, $timeout),
                        'timeout' => $timeout,
                        'on_headers' => $read,
                        'progress' => $progress,
                    ])
                    ->get($v->url);
            });
        } catch (Throwable $e) {
            $e = $this->rootCause($e, $headerError, $statusMessage);

            if ($e instanceof RangeIgnored) {
                return new RemotePass(true, false, false, null, null, null, 0, $e->reason);
            }

            $timedOut = $e instanceof ConnectException || $e instanceof ConnectionException;

            if (! ($aborted || $timedOut) || $meta === null) {
                throw $e;
            }

            // Cortada por el presupuesto de la pasada (o por el tope de bytes): lo escrito se conserva en el parcial.
            $aborted = true;
        }

        if ($response !== null) {
            try {
                $meta ??= $this->readHeaders($response->toPsrResponse(), $offset, $policy, $statusMessage, $validator, $knownTotal);
                $cap = $meta['cap'] ?? $cap;
            } catch (RangeIgnored $e) {
                return new RemotePass(true, false, false, null, null, null, 0, $e->reason);
            }
        }

        if ($meta === null) {
            throw new ImportFailedException('El servidor remoto no devolvió el fichero.');
        }

        if ($meta['status'] === 416) {
            // Rango fuera de lo que tiene el remoto: o ya estaba completo, o cambio.
            return ($meta['total'] !== null && $meta['total'] === $offset)
                ? new RemotePass(false, true, true, $meta['total'], $validator, null, 0)
                : new RemotePass(true, false, false, null, null, null, 0, RangeIgnored::CHANGED);
        }

        fflush($sink);
        $written = max(0, (int) (fstat($sink)['size'] ?? 0) - $offset);

        if ($offset + $written > $cap) {
            throw new ImportFailedException('El fichero supera el tamaño máximo permitido.');
        }

        $complete = ! $aborted && ($meta['total'] === null || $offset + $written >= $meta['total']);

        return new RemotePass(false, $complete, $meta['ranges'], $meta['total'], $meta['validator'], $meta['mime'], $written, headers: $meta['headers'], status: $meta['status']);
    }

    /**
     * La causa real de un fallo: la que guardo `on_headers` o, si no, la primera excepcion nuestra de la cadena `previous`; y un 4xx
     * de una `RequestException` sin causa recuperable se trata como permanente (mirando el estado de la respuesta).
     */
    private function rootCause(Throwable $e, ?Throwable $headerError, Closure $statusMessage): Throwable
    {
        if ($headerError !== null) {
            return $headerError;
        }

        for ($p = $e; $p !== null; $p = $p->getPrevious()) {
            if ($p instanceof ImportFailedException || $p instanceof RangeIgnored || $p instanceof UnsafeUrlException) {
                return $p;
            }
        }

        if ($e instanceof RequestException && $e->hasResponse()) {
            $status = $e->getResponse()->getStatusCode();

            if ($status >= 400 && $status < 500 && ! in_array($status, self::TRANSIENT_4XX, true)) {
                return new ImportFailedException($statusMessage($status));
            }
        }

        return $e;
    }

    /**
     * Lee y valida las cabeceras de una respuesta. `null` en una redireccion. Lanza si es un error o si el tipo o el tamano no valen.
     *
     * @return array{status: int, total: ?int, validator: ?string, mime: ?string, ranges: bool, cap: int, headers?: array<string, list<string>>}|null
     */
    private function readHeaders(ResponseInterface $r, int $offset, Closure $policy, Closure $statusMessage, ?string $sentValidator = null, ?int $knownTotal = null): ?array
    {
        $status = $r->getStatusCode();

        if ($status >= 300 && $status < 400) {
            return null;
        }

        if ($status === 416) {
            $total = preg_match('#/(\d+)$#', $r->getHeaderLine('Content-Range'), $m) ? (int) $m[1] : null;

            return ['status' => 416, 'total' => $total, 'validator' => null, 'mime' => null, 'ranges' => true, 'cap' => PHP_INT_MAX];
        }

        // 5xx, 408, 425 y 429 son transitorios: el job reintenta con espera. El resto de errores no se arregla reintentando.
        if ($status >= 500 || in_array($status, self::TRANSIENT_4XX, true)) {
            throw new RuntimeException("El servidor remoto respondió {$status}.");
        }

        if ($status !== 200 && $status !== 206) {
            throw new ImportFailedException($statusMessage($status));
        }

        $etag = $r->getHeaderLine('ETag');
        $validator = ($etag !== '' && ! str_starts_with($etag, 'W/')) ? $etag : ($r->getHeaderLine('Last-Modified') ?: null);

        if ($offset > 0 && $status === 200) {
            // Con `If-Range`, un 200 es «no admito Range» (mismo validador) o «el fichero cambio» (otro validador).
            throw new RangeIgnored(match (true) {
                $sentValidator === null || $validator === null => null,
                $sentValidator === $validator => RangeIgnored::IGNORED,
                default => RangeIgnored::CHANGED,
            });
        }

        $mime = strtolower(trim(explode(';', $r->getHeaderLine('Content-Type'))[0]));

        if ($status === 206) {
            $total = preg_match('#^bytes\s+\d+-\d+/(\d+)$#i', trim($r->getHeaderLine('Content-Range')), $m) ? (int) $m[1] : null;
        } else {
            $length = trim($r->getHeaderLine('Content-Length'));
            $total = ctype_digit($length) ? (int) $length : null;
        }

        // Sin validador no se puede usar `If-Range`: el total declarado es la unica pista de que el remoto cambio entre pasadas.
        if ($offset > 0 && $knownTotal !== null && $total !== null && $total !== $knownTotal) {
            throw new RangeIgnored(RangeIgnored::CHANGED);
        }

        return [
            'status' => $status,
            'total' => $total,
            'validator' => $validator,
            'mime' => $mime !== '' ? $mime : null,
            'ranges' => $status === 206 || str_contains(strtolower($r->getHeaderLine('Accept-Ranges')), 'bytes'),
            'headers' => $r->getHeaders(),
            'cap' => $policy($mime !== '' ? $mime : null, $total),
        ];
    }
}
