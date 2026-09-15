<?php

namespace App\Data\AI;

final readonly class AIRequest
{
    public function __construct(
        public string $feature,
        public string $systemPrompt,
        public string $input,
        public array $schema,
        public ?string $model = null,
    ) {}
}
