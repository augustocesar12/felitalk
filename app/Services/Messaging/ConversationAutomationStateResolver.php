<?php

namespace App\Services\Messaging;

use App\Models\Conversation;

final class ConversationAutomationStateResolver
{
    public function resolve(Conversation $conversation, bool $refresh = false): ConversationAutomationState
    {
        if ($refresh) {
            $conversation->refresh();
        }

        if ($conversation->status === 'closed'
            || ($conversation->canonicalStatus()->value === 'closed' && $conversation->closed_at !== null)) {
            return ConversationAutomationState::Closed;
        }

        if ($conversation->assigned_user_id !== null
            && $conversation->assigned_at !== null
            && $this->isAttendable($conversation)
            && $this->hasHumanTakeoverEvidence($conversation)) {
            return ConversationAutomationState::HumanActive;
        }

        if (data_get($conversation->metadata, 'services_context.handoff') === true
            && ($conversation->requires_human || ! $conversation->bot_enabled)) {
            return ConversationAutomationState::HumanPending;
        }

        if ($conversation->assigned_user_id === null
            && in_array($conversation->status, ['waiting', 'pending_agent', 'transferred'], true)) {
            // A fresh guided request explicitly gives the bot control of an unassigned
            // conversation, even if a prior human transferred it to the queue.
            if ($conversation->bot_enabled && ! $conversation->requires_human
                && ((int) data_get($conversation->metadata, 'guided_scheduling.last_message_id', 0) > 0 || (data_get($conversation->metadata, 'services_context.schema_version') === 1 && data_get($conversation->metadata, 'services_context.handoff') !== true))) {
                return ConversationAutomationState::AutomationActive;
            }

            $latestQueueTransition = $conversation->events()
                ->where('organization_id', $conversation->organization_id)
                ->whereIn('event_type', ['conversation.transferred_department', 'conversation.reopened'])
                ->latest('id')
                ->first(['event_type', 'from_user_id']);
            if ($latestQueueTransition?->event_type === 'conversation.transferred_department'
                && $latestQueueTransition->from_user_id !== null) {
                return ConversationAutomationState::HumanPending;
            }
        }

        return ConversationAutomationState::AutomationActive;
    }

    private function isAttendable(Conversation $conversation): bool
    {
        return in_array($conversation->status, [
            'open', 'analysis', 'paused', 'pending_contact', 'pending_agent',
        ], true);
    }

    private function hasHumanTakeoverEvidence(Conversation $conversation): bool
    {
        $eventExists = $conversation->events()
            ->where('organization_id', $conversation->organization_id)
            ->whereIn('event_type', ['conversation.assigned', 'conversation.transferred_user'])
            ->where('to_user_id', $conversation->assigned_user_id)
            ->exists();

        if ($eventExists) {
            return true;
        }

        return $conversation->messages()
            ->where('organization_id', $conversation->organization_id)
            ->where('direction', 'outbound')
            ->where('outbound_source', OutboundMessageSource::Human->value)
            ->where('sender_user_id', $conversation->assigned_user_id)
            ->exists();
    }
}
