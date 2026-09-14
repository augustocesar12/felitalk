<?php

namespace App\Data\Meetings;

use DateTimeInterface;

final readonly class CreateMeetingDTO
{
    public function __construct(
        public int $organizationId,
        public string $title,
        public ?int $conversationId = null,
        public ?DateTimeInterface $startsAt = null,
        public array $metadata = [],
    ) {}

    public function toArray(): array
    {
        return array_filter([
            'organization_id' => $this->organizationId,
            'conversation_id' => $this->conversationId,
            'title' => $this->title,
            'starts_at' => $this->startsAt?->format(DATE_ATOM),
            'metadata' => $this->metadata ?: null,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
