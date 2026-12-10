<?php

namespace App\Http\Requests;

use App\Connectors\Network;
use Illuminate\Foundation\Http\FormRequest;

class ConnectionPlacesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $brand = $this->route('brand');
        abort_unless($this->user()->can('update', $brand), 404);
        $account = $this->route('account');
        abort_unless($this->user()->can('disconnect', $account) && $account->brand_id === $brand->id && in_array($account->network, [Network::Instagram, Network::Facebook], true), 404);

        return true;
    }

    public function rules(): array
    {
        return ['q' => ['required', 'string', 'min:2', 'max:100']];
    }
}
