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
        if (($intent->payload['human_precedence_exempt'] ?? false)
            || in_array($intent->priority, [OutboundMessagePriority::Critical, OutboundMessagePriority::High], true)
            || in_array($intent->source, [OutboundMessageSource::Human, OutboundMessageSource::Integration], true)
            || in_array($intent->purpose, [
                OutboundMessagePurpose::Transactional,
                OutboundMessagePurpose::Template,
                OutboundMessagePurpose::Notification,
            ], true)) {
            return false;
        }

        return $this->isInterruptible($intent);
    }

    private function isInterruptible(OutboundMessageIntent $intent): bool
    {
        if (in_array($intent->source, [
            OutboundMessageSource::Bot,
            OutboundMessageSource::Automation,
            OutboundMessageSource::AI,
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
