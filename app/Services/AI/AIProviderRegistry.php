<?php

namespace App\Services\AI;

use App\Contracts\AI\AIProvider;
use InvalidArgumentException;

final class AIProviderRegistry
{
    /** @param iterable<AIProvider> $providers */
    public function __construct(private readonly iterable $providers) {}

    public function get(?string $key = null): AIProvider
    {
        $key ??= (string) config('ai.default_provider', 'openai');
        foreach ($this->providers as $provider) {
            if ($provider->key() === $key) {
                return $provider;
            }
        }
        throw new InvalidArgumentException("AI provider [{$key}] is not registered.");
    }
}
