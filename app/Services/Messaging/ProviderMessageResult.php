<?php

namespace App\Services\Messaging;

final readonly class ProviderMessageResult
{
    public function __construct(
        public bool $ok,
        public ?int $status = null,
        public ?string $providerMessageId = null,
        public mixed $body = null,
        public ?string $endpoint = null,
        public ?int $elapsedMilliseconds = null,
        public array $metadata = [],
    ) {}

    public static function fromLegacy(array $result): self
    {
        return new self(
            ok: (bool) ($result['ok'] ?? false),
            status: isset($result['status']) ? (int) $result['status'] : null,
            providerMessageId: $result['external_message_id'] ?? null,
            body: $result['body'] ?? null,
            endpoint: $result['endpoint'] ?? null,
            elapsedMilliseconds: isset($result['elapsed_ms']) ? (int) $result['elapsed_ms'] : null,
            metadata: array_diff_key($result, array_flip([
                'ok', 'status', 'external_message_id', 'body', 'endpoint', 'elapsed_ms',
            ])),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_merge($this->metadata, [
            'ok' => $this->ok,
            'status' => $this->status,
            'external_message_id' => $this->providerMessageId,
            'body' => $this->body,
            'endpoint' => $this->endpoint,
            'elapsed_ms' => $this->elapsedMilliseconds,
        ]);
    }
}
