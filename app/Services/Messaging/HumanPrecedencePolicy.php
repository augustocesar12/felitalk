<?php

namespace App\Services\Messaging;

final class HumanPrecedencePolicy implements GovernorPolicy
{
    public function evaluate(
        OutboundMessageIntent $intent,
        GovernorEvaluationContext $context,
    ): ?GovernorDecision {
        if (! config('message_governor.human_precedence.enabled', false)) {
            return null;
        }

        if (in_array($context->automationState, [
            ConversationAutomationState::HumanActive,
            ConversationAutomationState::HumanPending,
        ], true)) {
            $context->metadata['automation_state'] = $context->automationState->value;
        }

        if (! $this->appliesTo($intent)) {
            $context->metadata['policy_exemptions']['human_precedence'] = $this->exemptionReason($intent);

            return null;
        }

        if ($context->automationState === ConversationAutomationState::Closed
            && $this->isInterruptible($intent)) {
            return GovernorDecision::suppress(
                GovernorReasonCode::ConversationClosed,
                GovernorPolicyVersion::CURRENT,
                ['automation_state' => $context->automationState->value],
            );
        }

        if ($context->automationState === ConversationAutomationState::HumanPending
            && $this->isCurrentGuidedHandoffNotice($intent, $context)) {
            $context->metadata['policy_exemptions']['human_precedence'] = 'verified_guided_handoff_notice';

            return null;
        }

        if (in_array($context->automationState, [
            ConversationAutomationState::HumanActive,
            ConversationAutomationState::HumanPending,
        ], true) && $this->isInterruptible($intent)) {
            return GovernorDecision::suppress(
                GovernorReasonCode::HumanPrecedence,
                GovernorPolicyVersion::CURRENT,
                ['automation_state' => $context->automationState->value],
            );
        }

        return null;
    }

    private function isCurrentGuidedHandoffNotice(OutboundMessageIntent $intent, GovernorEvaluationContext $context): bool
    {
        $conversation = $context->conversation;
        $state = (array) data_get($conversation->metadata, 'guided_scheduling', []);
        $notice = (array) ($state['handoff_notice'] ?? []);
        $incomingId = (int) ($notice['incoming_message_id'] ?? 0);
        if ($intent->source !== OutboundMessageSource::Automation
            || $intent->purpose !== OutboundMessagePurpose::Conversation
            || ($intent->payload['legacy_source'] ?? null) !== 'guided_scheduling'
            || $intent->organizationId !== (int) $conversation->organization_id
            || $intent->conversationId !== (int) $conversation->id
            || $intent->whatsappInstanceId !== (int) $conversation->whatsapp_instance_id
            || $conversation->assigned_user_id !== null
            || $conversation->status === 'closed'
            || ! $conversation->requires_human || $conversation->bot_enabled
            || ($state['handoff'] ?? false) !== true
            || $incomingId < 1
            || (int) ($state['last_message_id'] ?? 0) !== $incomingId
            || (int) ($state['version'] ?? 0) !== (int) ($notice['context_version'] ?? -1)
            || (int) ($notice['message_id'] ?? 0) !== $intent->messageId
            || (int) ($notice['expires_at'] ?? 0) < now()->timestamp
            || ! hash_equals((string) ($notice['body_hash'] ?? ''), hash('sha256', (string) $intent->content))) {
            return false;
        }

        // Do not interrupt a later customer turn or a human response, even while unassigned.
        return ! $conversation->messages()
            ->where('organization_id', $intent->organizationId)
            ->where('id', '>', $incomingId)
            ->where(function ($query): void {
                $query->where('direction', 'inbound')
                    ->orWhere('outbound_source', OutboundMessageSource::Human->value)
                    ->orWhere('sender_type', 'attendant');
            })->exists();
    }

    public function appliesTo(OutboundMessageIntent $intent): bool
    {
        if ($this->isVerifiedClosure($intent)
            || $intent->source === OutboundMessageSource::Human
            || $intent->hasVerifiedTransactionalPurpose()
            || ($intent->source === OutboundMessageSource::System
                && $intent->purpose === OutboundMessagePurpose::Notification)) {
            return false;
        }

        return $this->isInterruptible($intent);
    }

    private function exemptionReason(OutboundMessageIntent $intent): string
    {
        return match (true) {
            $intent->source === OutboundMessageSource::Human => 'human_sender',
            $this->isVerifiedClosure($intent) => 'conversation_closure',
            $intent->hasVerifiedTransactionalPurpose() => 'verified_payment_transaction',
            $intent->source === OutboundMessageSource::System
                && $intent->purpose === OutboundMessagePurpose::Notification => 'internal_operational_notification',
            default => 'not_interruptible_category',
        };
    }

    private function isVerifiedClosure(OutboundMessageIntent $intent): bool
    {
        return $intent->source === OutboundMessageSource::System
            && $intent->purpose === OutboundMessagePurpose::Status
            && ($intent->payload['legacy_source'] ?? null) === 'conversation_closure'
            && ($intent->payload['human_precedence_exempt'] ?? false) === true;
    }

    private function isInterruptible(OutboundMessageIntent $intent): bool
    {
        if (in_array($intent->source, [
            OutboundMessageSource::Bot,
            OutboundMessageSource::Automation,
            OutboundMessageSource::AI,
            OutboundMessageSource::Integration,
        ], true)) {
            return true;
        }

        return $intent->source === OutboundMessageSource::System
            && in_array($intent->purpose, [
                OutboundMessagePurpose::Conversation,
                OutboundMessagePurpose::Greeting,
                OutboundMessagePurpose::Status,
                OutboundMessagePurpose::Campaign,
            ], true);
    }
}
