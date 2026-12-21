<?php

namespace App\Services\Studio\Bulk;

use Carbon\CarbonImmutable;

/** Una fila ya comprobada: lo que creará o los problemas que lo impiden. */
final readonly class BulkRow
{
    /**
     * @param  array<string, string|array{id: string, width: int, height: int}>  $content  por clave de hueco
     * @param  list<array{code: string, column: ?string, message: string}>  $problems
     */
    public function __construct(
        public int $position,
        public string $name,
        public ?CarbonImmutable $scheduledAt,
        public array $content,
        public array $problems,
    ) {}

    public function isValid(): bool
    {
        return $this->problems === [];
    }

    public function reason(): string
    {
        return implode(' ', array_column($this->problems, 'message'));
    }
}
