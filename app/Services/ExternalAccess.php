<?php

namespace App\Services;

use App\Connectors\Network;
use App\Enums\Audience;
use App\Enums\ContentType;
use App\Enums\PostStatus;
use App\Models\Autolist;
use App\Models\Brand;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\PostTarget;
use App\Models\Report;
use App\Models\SocialAccount;
use App\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Rechazos (403) de los clientes externos ante las redes que solo se gestionan desde la web (`Network::isWebOnly()`).
 * Se llama DESPUÉS de comprobar la propiedad: un recurso ajeno sigue respondiendo 404, sin distinguirse de uno inexistente.
 * Para la web no rechaza nada: los servicios que comparten ambos pasan su audiencia.
 */
final class ExternalAccess
{
    public static function message(Network $network): string
    {
        return $network->label().' solo está disponible en la web de Social Scheduler.';
    }

    /**
     * Aviso para las cifras de una marca (o de todas) que se calculan sin estas redes: vacío si no tiene ninguna.
     *
     * @return array{web_only_networks?: list<string>}
     */
    public static function notice(User $user, ?Brand $brand = null): array
    {
        $missing = Audience::External->hiddenAmong(SocialAccount::ownedBy($user->id)
            ->whereIn('brand_id', $brand === null ? Brand::ownedBy($user->id)->select('id') : [$brand->id])->distinct()->pluck('network'));

        return $missing === [] ? [] : ['web_only_networks' => $missing];
    }

    /** @param  Network|string|null  $network  un valor que no es una red lo valida quien lo recibe */
    public static function assertNetwork(Network|string|null $network, Audience $audience = Audience::External): void
    {
        $network = is_string($network) ? Network::tryFrom($network) : $network;
        if ($network !== null && ! $audience->sees($network)) {
            throw new AccessDeniedHttpException(self::message($network));
        }
    }

    /**
     * Destinos que pide el cliente, con el `account_id` interno ya resuelto entre las cuentas del usuario.
     *
     * @param  mixed  $targets  lo que no es una lista de destinos lo valida quien lo recibe
     */
    public static function assertTargets(User $user, mixed $targets, Audience $audience = Audience::External): void
    {
        $targets = array_filter(is_array($targets) ? $targets : [], is_array(...));
        self::assertNetworks(self::networksOf($targets), $audience);
        $ids = array_filter(array_column($targets, 'account_id'), is_numeric(...));
        self::assertNetworks($ids === [] ? [] : SocialAccount::ownedBy($user->id)->whereIn('id', $ids)->pluck('network'), $audience);
    }

    /** @param  array<mixed>  $uuids  cuentas pedidas por su identificador público; una ajena o que no existe la rechaza quien la resuelve */
    public static function assertAccounts(User $user, array $uuids, Audience $audience = Audience::External): void
    {
        self::assertNetworks(SocialAccount::ownedBy($user->id)->whereIn('uuid', array_filter($uuids, is_string(...)))->pluck('network'), $audience);
    }

    /** Consultar por su identificador algo que solo va a redes de la web. */
    public static function assertReadable(Post|PostSeries $resource, Audience $audience = Audience::External): void
    {
        $networks = collect($resource instanceof Post ? $resource->targets()->pluck('network') : self::networksOf($resource->payload['targets'] ?? []));
        if (! $audience->seesAny($networks)) {
            self::assertNetworks($networks, $audience);
        }
    }

    /** Cambiar algo que incluye una red de la web: se rechaza entero, también para sus demás destinos. */
    public static function assertWritable(Post|PostSeries|Autolist $resource, Audience $audience = Audience::External): void
    {
        self::assertNetworks(match (true) {
            $resource instanceof Post => $resource->targets()->pluck('network'),
            $resource instanceof PostSeries => [...self::networksOf($resource->payload['targets'] ?? []), ...self::pendingNetworks($resource)],
            default => self::networksOf($resource->targets ?? []),
        }, $audience);
    }

    /**
     * Un informe pedido por un cliente externo ya se genera sin estas redes. El de la web se rechaza si alguna es fuente suya o, mientras sus
     * fuentes no consten (informe antiguo, en curso, fallido o de una cuenta que ya no existe), si la marca tiene o ha tenido alguna.
     */
    public static function assertReport(Report $report): void
    {
        if ($report->audience === Audience::External) {
            return;
        }
        self::assertNetwork($report->competitor_network);
        $accounts = SocialAccount::ownedBy($report->user_id);
        $sources = $report->isReady() ? $report->source_account_ids : null;
        if ($sources !== null) {
            $networks = (clone $accounts)->whereIn('id', $sources)->pluck('network');
            self::assertNetworks($networks, Audience::External);
            if ($networks->count() === count($sources)) {
                return;
            }
        }
        self::assertNetworks($accounts->where('brand_id', $report->brand_id)->distinct()->pluck('network'), Audience::External);
        self::assertNetworks(PostTarget::ownedBy($report->user_id)->whereIn('post_id', Post::ownedBy($report->user_id)->withTrashed()
            ->where('brand_id', $report->brand_id)->select('id'))->distinct()->pluck('network'), Audience::External);
    }

    /**
     * @param  iterable<mixed>  $targets  destinos guardados en JSON: su tipo de contenido dice de qué red son, aunque la cuenta ya no exista
     * @return list<Network>
     */
    public static function networksOf(iterable $targets): array
    {
        return collect($targets)->map(fn (mixed $t) => is_string($t['content_type'] ?? null) ? ContentType::tryFrom($t['content_type'])?->network() : null)
            ->filter()->unique()->values()->all();
    }

    /** @return iterable<Network> Redes de las ocurrencias que aún cambian con su serie: desde la web se les puede haber añadido otra. */
    private static function pendingNetworks(PostSeries $series): iterable
    {
        return PostTarget::ownedBy($series->user_id)->whereIn('post_id', Post::ownedBy($series->user_id)->where('series_id', $series->id)
            ->whereIn('status', [PostStatus::Draft->value, PostStatus::Scheduled->value])->select('id'))->distinct()->pluck('network');
    }

    /** @param  iterable<Network>  $networks */
    public static function assertNetworks(iterable $networks, Audience $audience): void
    {
        foreach ($networks as $network) {
            self::assertNetwork($network, $audience);
        }
    }
}
