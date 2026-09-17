<?php

namespace App\Data\Meetings;

use Illuminate\Support\Carbon;
use UnexpectedValueException;

final readonly class MeetingDTO
{
    public function __construct(
        public string $id,
        public string $status,
        public ?string $joinUrl = null,
        public ?Carbon $startsAt = null,
        public ?Carbon $endedAt = null,
        public array $metadata = [],
        public ?string $hostUrl = null,
        public ?string $guestUrl = null,
        public ?Carbon $expiresAt = null,
    ) {}

    public static function fromArray(array $data): self
    {
        if (blank($data['id'] ?? $data['meeting_id'] ?? null) || blank($data['status'] ?? null)) {
            throw new UnexpectedValueException('FeliMeet returned an invalid meeting payload.');
        }

        return new self(
            id: (string) ($data['id'] ?? $data['meeting_id']),
            status: (string) $data['status'],
            joinUrl: isset($data['join_url']) ? (string) $data['join_url'] : null,
            startsAt: filled($data['starts_at'] ?? null) ? Carbon::parse($data['starts_at']) : null,
            endedAt: filled($data['ended_at'] ?? null) ? Carbon::parse($data['ended_at']) : null,
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
            hostUrl: isset($data['host_url']) ? (string) $data['host_url'] : null,
            guestUrl: isset($data['guest_url']) ? (string) $data['guest_url'] : null,
            expiresAt: filled($data['expires_at'] ?? null) ? Carbon::parse($data['expires_at']) : null,
        );
    }
}
