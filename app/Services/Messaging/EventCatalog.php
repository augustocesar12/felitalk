<?php

namespace App\Services\Messaging;

final class EventCatalog
{
    public const VERSION = 1;

    public const EVENTS = [
        'message.received', 'message.transcribed', 'message.sent', 'message.failed',
        'conversation.created', 'conversation.assigned', 'conversation.transferred',
        'conversation.human_taken_over', 'conversation.automation_resumed',
        'conversation.status_changed', 'conversation.closed',
        'contact.created', 'contact.updated',
        'opportunity.created', 'opportunity.stage_changed', 'opportunity.won', 'opportunity.lost',
        'sla.warning', 'sla.breached', 'automation.triggered',
        'ai.intent_detected', 'ai.opportunity_suggested', 'ai.summary_generated',
        'meeting.created', 'meeting.started', 'meeting.participant_joined',
        'meeting.participant_left', 'meeting.ended', 'meeting.failed',
    ];

    public static function all(bool $includeWildcard = true): array
    {
        return $includeWildcard ? [...self::EVENTS, '*'] : self::EVENTS;
    }
}
