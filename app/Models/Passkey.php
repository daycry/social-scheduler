<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUuid;
use Laravel\Passkeys\Passkey as BasePasskey;

class Passkey extends BasePasskey
{
    use HasPublicUuid;
}
