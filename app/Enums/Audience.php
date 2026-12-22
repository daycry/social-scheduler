<?php

namespace App\Enums;

use App\Connectors\Network;
use Illuminate\Http\Request;

/**
 * Quién recibe unos datos. La web (y las tareas propias de la aplicación, como publicar, los informes o los correos) ve todas las redes;
 * fuera de ella (MCP, API con claves, webhooks y proveedores de IA) no salen las que `Network::isWebOnly()` reserva a la web.
 * Se pasa siempre como parámetro: ni ámbitos globales ni estado de la petición.
 */
enum Audience: string
{
    case Web = 'web';
    case External = 'external';

    /** Los controladores compartidos por la web y la API se distinguen por el nombre de su ruta. */
    public static function of(Request $request): self
    {
        return $request->routeIs('api.*') ? self::External : self::Web;
    }

    public function sees(Network $network): bool
    {
        return $this === self::Web || ! $network->isWebOnly();
    }

    /**
     * ¿Le queda algo que ver de lo que va a estas redes? Solo es falso si todas están ocultas; sin redes no hay nada que ocultar.
     *
     * @param  iterable<Network>  $networks
     */
    public function seesAny(iterable $networks): bool
    {
        $networks = collect($networks);

        return $networks->isEmpty() || $networks->contains($this->sees(...));
    }

    /** @return list<string> Valores de las redes que no ve (vacía en la web), para excluirlas en una consulta. */
    public function hiddenNetworks(): array
    {
        return array_values(array_map(fn (Network $n) => $n->value, array_filter(Network::cases(), fn (Network $n) => ! $this->sees($n))));
    }

    /**
     * @param  iterable<Network>  $networks
     * @return list<string> Las de esta lista que no ve, sin repetir: es el `web_only_networks` de las respuestas.
     */
    public function hiddenAmong(iterable $networks): array
    {
        return collect($networks)->reject(fn (Network $n) => $this->sees($n))->map(fn (Network $n) => $n->value)->unique()->values()->all();
    }
}
