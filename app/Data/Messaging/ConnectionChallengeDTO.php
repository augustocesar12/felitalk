<?php

namespace App\Data\Messaging;

use Carbon\CarbonImmutable;

final readonly class ConnectionChallengeDTO
{
    public function __construct(
        public string $type,
        public ?string $qrPayload,
        public ?string $pairingCode,
        public CarbonImmutable $expiresAt,
        public string $providerStatus = 'connecting',
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'challenge_type' => $this->type,
            'qr_code' => $this->qrPayload,
            'pairing_code' => $this->pairingCode,
            'expires_at' => $this->expiresAt->toIso8601String(),
            'provider_status' => $this->providerStatus,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
