<?php

namespace App\Data\Meetings;

use Illuminate\Support\Carbon;
use UnexpectedValueException;

final readonly class MeetingInviteDTO
{
    public function __construct(
        public string $identity,
        public ?string $displayName = null,
        public ?string $inviteId = null,
        public ?string $joinUrl = null,
        public ?Carbon $expiresAt = null,
        public array $metadata = [],
    ) {}

    public function toArray(): array
    {
        return array_filter([
            'identity' => $this->identity,
            'display_name' => $this->displayName,
            'metadata' => $this->metadata ?: null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    public static function fromArray(array $data): self
    {
        if (blank($data['identity'] ?? null) || blank($data['id'] ?? null)) {
            throw new UnexpectedValueException('FeliMeet returned an invalid invitation payload.');
        }

        return new self(
            identity: (string) ($data['identity'] ?? ''),
            displayName: isset($data['display_name']) ? (string) $data['display_name'] : null,
            inviteId: isset($data['id']) ? (string) $data['id'] : null,
            joinUrl: isset($data['join_url']) ? (string) $data['join_url'] : null,
            expiresAt: filled($data['expires_at'] ?? null) ? Carbon::parse($data['expires_at']) : null,
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }
}
