<?php

namespace App\Connectors\Contracts;

interface RevokesAccessToken
{
    public function revokeAccessToken(string $accessToken): void;
}
