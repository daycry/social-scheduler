<?php

namespace Tests\Support;

use App\Models\Campaign;
use App\Models\MediaAsset;
use App\Models\SocialAccount;

/** Project database fixtures into the HTTP shape when an integration test also calls an internal service. */
final class PostInputFixture
{
    public static function forHttp(array $payload): array
    {
        if (isset($payload['campaign_id'])) {
            $payload['campaign_id'] = Campaign::withoutUserScope()->findOrFail($payload['campaign_id'])->uuid;
        }
        if (is_array($payload['media'] ?? null)) {
            $payload['media'] = array_map(fn ($id) => MediaAsset::withoutUserScope()->findOrFail($id)->uuid, $payload['media']);
        }
        if (is_array($payload['targets'] ?? null)) {
            foreach ($payload['targets'] as &$target) {
                if (isset($target['account_id'])) {
                    $target['account_id'] = SocialAccount::withoutUserScope()->findOrFail($target['account_id'])->uuid;
                }
                if (is_array($target['media'] ?? null)) {
                    foreach ($target['media'] as &$media) {
                        foreach (['id', 'cover_id'] as $field) {
                            if (isset($media[$field]) && is_int($media[$field])) {
                                $media[$field] = MediaAsset::withoutUserScope()->findOrFail($media[$field])->uuid;
                            }
                        }
                    }
                    unset($media);
                }
            }
            unset($target);
        }

        return $payload;
    }
}
