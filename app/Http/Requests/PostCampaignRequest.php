<?php

namespace App\Http\Requests;

use App\Models\Campaign;
use App\Support\PublicId;
use Illuminate\Foundation\Http\FormRequest;

class PostCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('post'));
    }

    public function campaignId(): ?int
    {
        return PublicId::resolve(Campaign::ownedBy($this->user()), $this->validated('campaign_id'), 'campaign_id');
    }

    public function rules(): array
    {
        return ['campaign_id' => ['present', 'nullable', PublicId::FORMAT]];
    }
}
