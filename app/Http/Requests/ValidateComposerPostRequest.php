<?php

namespace App\Http\Requests;

use App\Models\Brand;
use App\Models\Post;
use App\Support\PublicId;

class ValidateComposerPostRequest extends PostRequest
{
    public function rules(): array
    {
        return parent::rules() + ['post_id' => ['nullable', PublicId::FORMAT]];
    }

    public function editingPost(Brand $brand): ?Post
    {
        $uuid = $this->validated('post_id');

        return $uuid === null ? null : Post::ownedBy($this->user())
            ->where('brand_id', $brand->id)->where('uuid', $uuid)->firstOrFail();
    }
}
