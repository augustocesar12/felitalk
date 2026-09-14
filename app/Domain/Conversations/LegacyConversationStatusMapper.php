<?php

namespace App\Domain\Conversations;

final class LegacyConversationStatusMapper
{
    public function toCanonical(?string $legacyStatus): ConversationStatus
    {
        return match ($legacyStatus) {
            'waiting', 'pending_agent', 'transferred' => ConversationStatus::WaitingAgent,
            'open', 'analysis' => ConversationStatus::InService,
            'pending_contact' => ConversationStatus::WaitingCustomer,
            'paused' => ConversationStatus::WaitingInternal,
            'resolved', 'canceled' => ConversationStatus::Resolved,
            'closed' => ConversationStatus::Closed,
            default => ConversationStatus::New,
        };
    }

    public function toLegacy(ConversationStatus $status): string
    {
        return match ($status) {
            ConversationStatus::New, ConversationStatus::WaitingAgent => 'waiting',
            ConversationStatus::InService => 'open',
            ConversationStatus::WaitingCustomer => 'pending_contact',
            ConversationStatus::WaitingInternal => 'paused',
            ConversationStatus::Resolved => 'resolved',
            ConversationStatus::Closed => 'closed',
        };
    }
}
