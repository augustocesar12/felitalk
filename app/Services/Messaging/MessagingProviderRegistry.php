<?php

namespace App\Services\Messaging;

use App\Models\WhatsappInstance;
use InvalidArgumentException;

final class MessagingProviderRegistry
{
    /** @var array<string, MessagingProvider> */
    private array $providers = [];

    /** @param iterable<MessagingProvider> $providers */
    public function __construct(iterable $providers = [])
    {
        foreach ($providers as $provider) {
            $this->register($provider);
        }
    }

    public function register(MessagingProvider $provider): void
    {
        $this->providers[$provider->key()] = $provider;
    }

    public function get(string $provider): MessagingProvider
    {
        $key = match ($provider) {
            'meta', 'meta_cloud_api' => 'whatsapp_cloud_api',
            'evolution' => 'evolution_go',
            default => $provider,
        };

        return $this->providers[$key]
            ?? throw new InvalidArgumentException("Unsupported messaging provider [{$provider}].");
    }

    public function forInstance(WhatsappInstance $instance): MessagingProvider
    {
        return $this->get((string) $instance->provider);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->providers);
    }
}
