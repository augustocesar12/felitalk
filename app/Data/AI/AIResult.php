<?php

namespace App\Data\AI;

final readonly class AIResult
{
    public function __construct(
        public array $output,
        public string $provider,
        public string $model,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public ?string $responseId = null,
    ) {}
}
