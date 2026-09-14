<?php

namespace App\Domain\Conversations;

use DomainException;

final class ConversationStateMachine
{
    /** @var array<string, list<ConversationStatus>> */
    private const TRANSITIONS = [
        'new' => [ConversationStatus::WaitingAgent],
        'waiting_agent' => [ConversationStatus::InService],
        'in_service' => [ConversationStatus::WaitingCustomer, ConversationStatus::WaitingInternal, ConversationStatus::Resolved],
        'waiting_customer' => [ConversationStatus::InService],
        'waiting_internal' => [ConversationStatus::InService],
        'resolved' => [ConversationStatus::InService, ConversationStatus::Closed],
        'closed' => [],
    ];

    public function canTransition(ConversationStatus $from, ConversationStatus $to): bool
    {
        return $from === $to || in_array($to, self::TRANSITIONS[$from->value], true);
    }

    public function assertCanTransition(ConversationStatus $from, ConversationStatus $to): void
    {
        if (! $this->canTransition($from, $to)) {
            throw new DomainException("Conversation cannot transition from [{$from->value}] to [{$to->value}].");
        }
    }
}
