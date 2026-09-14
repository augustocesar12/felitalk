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
    ) {}

    public static function fromArray(array $data): self
    {
        if (blank($data['id'] ?? null) || blank($data['status'] ?? null)) {
            throw new UnexpectedValueException('FeliMeet returned an invalid meeting payload.');
        }

        return new self(
            id: (string) $data['id'],
            status: (string) $data['status'],
            joinUrl: isset($data['join_url']) ? (string) $data['join_url'] : null,
            startsAt: filled($data['starts_at'] ?? null) ? Carbon::parse($data['starts_at']) : null,
            endedAt: filled($data['ended_at'] ?? null) ? Carbon::parse($data['ended_at']) : null,
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }
}
