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
