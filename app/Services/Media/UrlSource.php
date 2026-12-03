<?php

namespace App\Services\Media;

use App\Services\SafeRemoteFetcher;
use Closure;

/** Identifica el origen remoto y aplica las restricciones propias del proveedor en cada salto. */
class UrlSource implements RemoteSource
{
    public function __construct(private readonly SafeRemoteFetcher $fetcher, protected readonly string $url) {}

    public function fetch($sink, int $offset, ?string $validator, Closure $policy, int $cap, float $deadline, ?int $knownTotal = null): RemotePass
    {
        return $this->fetcher->fetchPass($this->url, $sink, $offset, $validator, $policy, $cap, $deadline, $knownTotal,
            headersFor: function (ValidatedUrl $url, array $headers): array {
                $this->assertAllowed($url);

                return $this->headersFor($url, $headers);
            }, messageFor: $this->statusMessage(...));
    }

    /** Cabeceras de UNA peticion (cada salto de redireccion pasa por aqui). Las fuentes con credenciales las restringen al host que toca. */
    protected function headersFor(ValidatedUrl $v, array $headers): array
    {
        return $headers;
    }

    /** Gancho para restringir los destinos (cada salto, incluido el primero). Lanza `UnsafeUrlException` si no vale. */
    protected function assertAllowed(ValidatedUrl $v): void {}

    /** Mensaje de un error 4xx permanente del remoto. */
    protected function statusMessage(int $status): ?string
    {
        return null;
    }

    public function name(): string
    {
        return SafeRemoteFetcher::filename($this->url);
    }

    public function reference(): string
    {
        $p = parse_url($this->url) ?: [];

        return ($p['scheme'] ?? 'https').'://'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '').($p['path'] ?? '');
    }
}
