<?php

namespace App\Services;

use App\Connectors\LinkedIn\LinkedInPostOptions;
use App\Connectors\Mastodon\MastodonLimits;
use App\Connectors\Mastodon\MastodonPostOptions;
use App\Connectors\Meta\Instagram\InstagramAudio;
use App\Connectors\Meta\Instagram\InstagramPostOptions;
use App\Connectors\Network;
use App\Connectors\Pinterest\PinterestPostOptions;
use App\Enums\Audience;
use App\Enums\ContentType;
use App\Models\SocialAccount;
use Illuminate\Support\Collection;

/** Representacion unica de una cuenta conectada para la API v1 y el MCP: sus capacidades y los tipos de contenido que admite. Nunca expone tokens. */
class AccountPresenter
{
    /**
     * Cuentas de una marca que ven los clientes externos. `web_only_networks` avisa de que tiene otras que solo se gestionan desde la web.
     *
     * @param  Collection<int, SocialAccount>  $accounts
     * @return array{accounts: list<array<string, mixed>>, web_only_networks?: list<string>}
     */
    public function listing(Collection $accounts): array
    {
        $webOnly = Audience::External->hiddenAmong($accounts->pluck('network'));

        return ['accounts' => $accounts->filter(fn (SocialAccount $a) => Audience::External->sees($a->network))->map($this->present(...))->values()->all()]
            + ($webOnly === [] ? [] : ['web_only_networks' => $webOnly]);
    }

    /** @return array<string, mixed> */
    private function present(SocialAccount $a): array
    {
        $network = $a->network instanceof Network ? $a->network : Network::from($a->network);

        return [
            'id' => $a->uuid,
            'network' => $a->network->value,
            'name' => $a->name,
            'username' => $a->username,
            'status' => $a->status,
            'audio' => AudioCapabilities::forAccount($a),
            'instagram_presets' => $a->network === Network::Instagram ? InstagramPostOptions::capabilities() : null,
            'linkedin' => $a->network === Network::LinkedIn ? LinkedInPostOptions::capabilities($a) : null,
            'pinterest' => $a->network === Network::Pinterest ? PinterestPostOptions::capabilities($a) : null,
            'visibilities' => $a->network === Network::Mastodon ? MastodonPostOptions::capabilities() : null,
            'limits' => $a->network === Network::Mastodon ? MastodonLimits::forComposer($a) : null,
            'instagram_audio' => $a->network === Network::Instagram ? [
                'available' => InstagramAudio::unavailableReason($a) === null,
                'reason' => InstagramAudio::unavailableReason($a),
                'content_types' => ['instagram_reel'],
            ] : null,
            // false = red apagada en esta instalacion (BLUESKY_ENABLED=false): sin tipos de contenido y create_post la rechaza.
            'available' => $network->isAvailable(),
            'content_types' => array_values(array_map(
                fn (ContentType $t) => $t->value,
                array_filter(ContentType::forNetwork($network), fn (ContentType $t) => $t->isOffered()),
            )),
        ];
    }
}
