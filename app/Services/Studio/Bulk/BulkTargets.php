<?php

namespace App\Services\Studio\Bulk;

use App\Connectors\Network;
use App\Connectors\Pinterest\PinterestPostOptions;
use App\Enums\ContentType;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\MediaValidator;
use App\Services\SocialAccountService;
use App\Support\Ownership;
use Illuminate\Validation\ValidationException;

/** Destinos de los borradores de un lote: qué tipos admite cada cuenta para las imágenes del diseño y en qué formato exportarlas. */
final class BulkTargets
{
    public function __construct(private readonly SocialAccountService $accounts, private readonly MediaValidator $validator) {}

    /** @return list<array{id: string, name: string, network: string, network_label: string, active: bool, content_types: list<array{value: string, label: string}>, boards: list<array>}> */
    public function accounts(User $user, Brand $brand, int $pages): array
    {
        return $this->accounts->listForBrand($user, $brand)->map(fn (SocialAccount $account) => [
            'id' => $account->uuid, 'name' => $account->name, 'network' => $account->network->value, 'network_label' => $account->network->label(), 'active' => $account->isActive(),
            'content_types' => array_map(fn (ContentType $type) => ['value' => $type->value, 'label' => $type->label()], $this->types($account, $pages)),
            'boards' => $account->network === Network::Pinterest ? PinterestPostOptions::capabilities($account)['boards'] : [],
        ])->values()->all();
    }

    /**
     * @param  list<array{account_id: string, content_type?: ?string, options?: ?array}>  $targets
     * @return list<array{account: SocialAccount, type: ?ContentType, options: array}> en el orden pedido
     */
    public function resolve(User $user, Brand $brand, array $targets, int $pages): array
    {
        $accounts = SocialAccount::ownedBy($user->id)->where('brand_id', $brand->id)->whereIn('uuid', array_column($targets, 'account_id'))->get()->keyBy('uuid');

        return array_map(function (array $target) use ($accounts, $pages): array {
            $account = $accounts->get($target['account_id']);
            Ownership::ensure($account !== null);
            if ($account->status === SocialAccount::STATUS_DISCONNECTED) {
                throw ValidationException::withMessages(['publication.targets' => ["La cuenta {$account->name} ya no está conectada a la marca."]]);
            }
            $types = $this->types($account, $pages);
            $type = isset($target['content_type']) ? ContentType::tryFrom($target['content_type']) : ($types[0] ?? null);

            return ['account' => $account, 'type' => in_array($type, $types, true) ? $type : null, 'options' => $target['options'] ?? []];
        }, $targets);
    }

    /** JPEG si alguno de los destinos no admite PNG; todos los tipos de imagen admiten JPEG. */
    public function format(array $targets): string
    {
        foreach ($targets as $target) {
            if ($target['type'] !== null && ! in_array('image/png', $this->validator->spec($target['type'], MediaAsset::KIND_IMAGE, $target['account'])['image']['mimes'] ?? [], true)) {
                return 'jpeg';
            }
        }

        return 'png';
    }

    /**
     * Motivos por los que ninguna fila serviría para ese destino (tipo, proporciones, formato o tablero).
     *
     * @param  array{account: SocialAccount, type: ?ContentType, options: array}  $target
     * @return list<string>
     */
    public function errors(array $target, int $pages, int $width, int $height, string $format): array
    {
        $account = $target['account'];
        if ($target['type'] === null) {
            return ["{$account->name} ({$account->network->label()}) ".match (true) {
                ! $account->network->isAvailable() => 'no está disponible en esta instalación.',
                $pages === 1 => 'no admite publicaciones con una imagen.',
                default => "no admite publicaciones con {$pages} imágenes.",
            }];
        }

        return array_map(fn (string $error) => "{$account->name}: {$error}", [
            ...$this->validator->validate($target['type'], $this->images($pages, $width, $height, $format), null, $account),
            ...PinterestPostOptions::errors($target['options'], $target['type']),
        ]);
    }

    /** @return list<string> */
    public function textErrors(array $target, string $text): array
    {
        // Un texto vacío es válido: la publicación lleva la imagen y el borrador se completa después.
        return $text === '' ? [] : array_map(fn (string $error) => "{$target['account']->name}: {$error}", $this->validator->textErrors($target['type'], $text, $target['account']));
    }

    /** @return list<ContentType> tipos que admiten ese número de imágenes, con el de uso más general primero */
    private function types(SocialAccount $account, int $pages): array
    {
        return array_values(array_filter(ContentType::forNetwork($account->network), function (ContentType $type) use ($account, $pages): bool {
            if (! $type->isOffered()) {
                return false;
            }
            $media = $this->validator->spec($type, MediaAsset::KIND_IMAGE, $account)['media'];

            return in_array(MediaAsset::KIND_IMAGE, $media['kinds'], true) && $pages >= max(1, $media['min']) && $pages <= $media['max'];
        }));
    }

    /** @return list<MediaAsset> imágenes como las que producirá la exportación, para pasarlas por el mismo validador que un borrador */
    private function images(int $pages, int $width, int $height, string $format): array
    {
        return array_map(fn (int $page) => new MediaAsset(['original_name' => 'Página '.$page, 'mime' => 'image/'.$format, 'kind' => MediaAsset::KIND_IMAGE,
            'size' => 0, 'width' => $width, 'height' => $height, 'status' => MediaAsset::STATUS_READY]), range(1, $pages));
    }
}
