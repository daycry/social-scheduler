<?php

namespace App\Http\Requests;

use App\Connectors\Network;
use Illuminate\Foundation\Http\FormRequest;

class TikTokDirectPostRequest extends FormRequest
{
    public function authorize(): bool
    {
        $brand = $this->route('brand');
        abort_unless($this->user()->can('update', $brand), 404);
        $account = $this->route('account');
        abort_unless($this->user()->can('disconnect', $account) && $account->brand_id === $brand->id && in_array($account->network, [Network::TikTok], true), 404);

        return true;
    }

    public function rules(): array
    {
        return ['enabled' => ['required', 'boolean']];
    }
}
