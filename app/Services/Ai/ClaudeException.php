<?php

namespace App\Services\Ai;

use RuntimeException;

final class ClaudeException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $httpRejected = false)
    {
        parent::__construct($message);
    }
}
