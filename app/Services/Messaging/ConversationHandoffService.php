<?php

namespace App\Services\Messaging;

use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\DomainEvent;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use LogicException;

final readonly class ConversationHandoffService
{
    public function __construct(
        private DomainEventBus $events,
        private ConversationAutomationStateResolver $states,
        private PendingAutomationCancellationService $pendingAutomation,
    ) {}

    public function recordHumanTakeover(
        Conversation $conversation,
        User $assignedUser,
        string $reason,
        ConversationEvent $evidence,
    ): void {
        if ((int) $conversation->organization_id !== (int) $assignedUser->organization_id
            || (int) $conversation->assigned_user_id !== (int) $assignedUser->id
            || (int) $evidence->organization_id !== (int) $conversation->organization_id
            || (int) $evidence->conversation_id !== (int) $conversation->id
            || $this->states->resolve($conversation) !== ConversationAutomationState::HumanActive) {
            throw new LogicException('A tenant-scoped human takeover transition is required.');
        }

        $metadata = $conversation->metadata ?? [];
        unset($metadata['awaiting_department_selection'], $metadata['department_selection_prompted_at'], $metadata['department_selection_reception_cycle']);
        $conversation->forceFill(['metadata' => $metadata])->save();

        $this->events->record(
            (int) $conversation->organization_id,
            (int) $conversation->id,
            'conversation.human_taken_over',
            [
                'organization_id' => (int) $conversation->organization_id,
                'conversation_id' => (int) $conversation->id,
                'assigned_user_id' => (int) $assignedUser->id,
                'occurred_at' => now()->toISOString(),
                'reason' => $reason,
                'conversation_event_id' => (int) $evidence->id,
            ],
            'human-takeover:'.$conversation->id.':'.$evidence->id,
        );

        $cancelledCount = $this->pendingAutomation->cancelForHumanTakeover($conversation);

        Log::info('Conversation automation suspended by human takeover.', [
            'event' => 'conversation.automation_suspended',
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'assigned_user_id' => $assignedUser->id,
            'reason' => $reason,
            'automation_state' => ConversationAutomationState::HumanActive->value,
            'pending_automation_cancelled_count' => $cancelledCount,
        ]);
    }

    public function recordAutomationResumed(
        Conversation $conversation,
        string $reason,
        ConversationEvent $evidence,
    ): bool {
        if ((int) $evidence->organization_id !== (int) $conversation->organization_id
            || (int) $evidence->conversation_id !== (int) $conversation->id
            || $this->states->resolve($conversation) !== ConversationAutomationState::AutomationActive) {
            throw new LogicException('A tenant-scoped automation resume transition is required.');
        }

        $hadHumanTakeover = DomainEvent::query()
            ->where('organization_id', $conversation->organization_id)
            ->where('conversation_id', $conversation->id)
            ->where('type', 'conversation.human_taken_over')
            ->exists();
        if (! $hadHumanTakeover) {
            return false;
        }

        $this->events->record(
            (int) $conversation->organization_id,
            (int) $conversation->id,
            'conversation.automation_resumed',
            [
                'organization_id' => (int) $conversation->organization_id,
                'conversation_id' => (int) $conversation->id,
                'occurred_at' => now()->toISOString(),
                'reason' => $reason,
                'conversation_event_id' => (int) $evidence->id,
            ],
            'automation-resumed:'.$conversation->id.':'.$evidence->id,
        );

        Log::info('Conversation automation resumed after a real reopen transition.', [
            'event' => 'conversation.automation_resumed',
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'reason' => $reason,
            'automation_state' => ConversationAutomationState::AutomationActive->value,
        ]);

        return true;
    }
}
