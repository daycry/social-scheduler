<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\Pivot;

trait HasPublicUuid
{
    use HasUuids;

    private const PUBLIC_MODEL_FOREIGN_KEYS = [
        'assigned_user_id', 'author_id', 'autolist_id', 'avatar_media_id', 'brand_id', 'campaign_id',
        'design_export_id', 'design_id', 'export_id', 'folder_id', 'inbox_comment_id', 'last_item_id',
        'link_id', 'media_asset_id', 'media_id', 'output_media_id', 'owner_id', 'parent_id',
        'post_id', 'post_target_id', 'post_template_id', 'recycle_family_id', 'report_template_id',
        'schedule_id', 'series_id', 'site_id', 'smart_link_id', 'smart_link_block_id',
        'social_account_id', 'source_media_id', 'tokenable_id', 'user_id',
    ];

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function relationsToArray(): array
    {
        return array_diff_key(parent::relationsToArray(), array_filter($this->getRelations(), fn ($relation) => $relation instanceof Pivot));
    }

    public function attributesToArray(): array
    {
        $attributes = parent::attributesToArray();
        unset($attributes['uuid']);

        $foreignKeys = array_fill_keys(self::PUBLIC_MODEL_FOREIGN_KEYS, true);
        if ($this->getTable() === 'canva_jobs') {
            unset($foreignKeys['design_id']); // Canva's own design identifier
        }
        $attributes = array_diff_key($attributes, $foreignKeys);

        if (array_key_exists('id', $attributes)) {
            $attributes['id'] = $this->uuid;
        }

        return $attributes;
    }
}
