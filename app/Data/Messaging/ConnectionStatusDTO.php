<?php

namespace App\Data\Messaging;

final readonly class ConnectionStatusDTO
{
    /** @param array<string,mixed> $metadata */
    public function __construct(
        public bool $connected,
        public string $status,
        public bool $ready = false,
        public array $metadata = [],
    ) {}
}
