<?php

namespace App\Data\Meetings;

use Illuminate\Support\Carbon;
use UnexpectedValueException;

final readonly class MeetingWebhookDTO
{
    public const EVENTS = [
        'meeting.created', 'meeting.started', 'participant.joined',
        'participant.left', 'meeting.ended', 'meeting.cancelled', 'meeting.failed',
    ];

    public function __construct(
        public string $event,
        public string $meetingId,
        public Carbon $occurredAt,
        public ?string $participantId = null,
        public array $payload = [],
    ) {}

    public static function fromArray(array $data): self
    {
        $event = (string) ($data['event'] ?? '');
        if (! in_array($event, self::EVENTS, true) || blank($data['meeting_id'] ?? null)) {
            throw new UnexpectedValueException('FeliMeet returned an unsupported webhook payload.');
        }

        return new self(
            event: $event,
            meetingId: (string) $data['meeting_id'],
            occurredAt: Carbon::parse($data['occurred_at'] ?? now()),
            participantId: isset($data['participant_id']) ? (string) $data['participant_id'] : null,
            payload: $data,
        );
    }
}
