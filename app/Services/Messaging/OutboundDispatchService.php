<?php

namespace App\Services\Messaging;

use App\Models\ConversationMessage;
use Illuminate\Support\Facades\Log;
use Throwable;

final class OutboundDispatchService
{
    public function __construct(
        private readonly MessageGovernor $governor,
        private readonly GovernorDecisionRecorder $decisions,
        private readonly OutboundMessageSender $sender,
    ) {}

    public function dispatch(ConversationMessage $message): void
    {
        $message->refresh();
        if ($message->status !== 'pending' || $message->deleted_at) {
            return;
        }

        $intent = OutboundMessageIntent::fromMessage($message);

        try {
            $decision = $this->governor->evaluate($intent);
        } catch (Throwable $exception) {
            Log::error('Message Governor evaluation failed open.', [
                'event' => 'message_governor.evaluation_failed',
                'organization_id' => $intent->organizationId,
                'conversation_id' => $intent->conversationId,
                'whatsapp_instance_id' => $intent->whatsappInstanceId,
                'message_id' => $intent->messageId,
                'source' => $intent->source->value,
                'purpose' => $intent->purpose->value,
                'exception' => $exception::class,
            ]);

            // Phase 1 changes architecture only. Fail open preserves existing
            // delivery semantics, especially for human messages.
            $decision = GovernorDecision::allow(
                GovernorReasonCode::InternalErrorFailOpen,
                PassThroughMessageGovernor::POLICY_VERSION,
            );
        }

        if (! config('message_governor.enabled', false)
            && config('message_governor.shadow_enabled', false)
            && $decision->type === GovernorDecisionType::Suppress) {
            $shadowPolicy = match ($decision->reason) {
                GovernorReasonCode::HumanPrecedence,
                GovernorReasonCode::ConversationClosed => HumanPrecedencePolicy::class,
                GovernorReasonCode::DuplicateWithinWindow => DuplicateSuppressionPolicy::class,
                GovernorReasonCode::CooldownActive => ConversationCooldownPolicy::class,
                default => MessageGovernor::class,
            };
            Log::notice('Message Governor shadow policy would suppress this outbound message.', [
                'event' => 'message_governor.shadow_decision',
                'organization_id' => $intent->organizationId,
                'conversation_id' => $intent->conversationId,
                'message_id' => $intent->messageId,
                'source' => $intent->source->value,
                'purpose' => $intent->purpose->value,
                'policy' => $shadowPolicy,
                'would_decision' => GovernorDecisionType::Suppress->value,
                'reason' => $decision->reason->value,
                'governor_policy_version' => $decision->policyVersion,
            ]);
            $decision = GovernorDecision::allow(
                GovernorReasonCode::ShadowWouldSuppress,
                $decision->policyVersion,
                array_merge($decision->metadata, [
                    'shadow_policy' => $shadowPolicy,
                    'shadow_reason' => $decision->reason->value,
                    'would_decision' => GovernorDecisionType::Suppress->value,
                ]),
            );
        }

        $this->decisions->record($message, $intent, $decision);
        if ($decision->type === GovernorDecisionType::Suppress) {
            Log::notice('Outbound message suppressed by the Governor.', [
                'event' => match ($decision->reason) {
                    GovernorReasonCode::HumanPrecedence => 'message_governor.human_precedence_suppressed',
                    GovernorReasonCode::CooldownActive => 'message_governor.cooldown_suppressed',
                    GovernorReasonCode::DuplicateWithinWindow => 'message_governor.duplicate_prevented',
                    default => 'message_governor.message_suppressed',
                },
                'organization_id' => $intent->organizationId,
                'conversation_id' => $intent->conversationId,
                'whatsapp_instance_id' => $intent->whatsappInstanceId,
                'message_id' => $intent->messageId,
                'source' => $intent->source->value,
                'purpose' => $intent->purpose->value,
                'reason' => $decision->reason->value,
                'policy_version' => $decision->policyVersion,
                'duplicate_of_message_id' => $decision->metadata['duplicate_of_message_id'] ?? null,
                'window_seconds' => $decision->metadata['window_seconds'] ?? null,
                'cooldown_key' => $decision->metadata['cooldown_key'] ?? null,
                'last_allowed_at' => $decision->metadata['last_allowed_at'] ?? null,
            ]);

            return;
        }
        if (isset($decision->metadata['automation_state'])
            && $intent->source !== OutboundMessageSource::Human) {
            Log::info('Outbound automation explicitly allowed during human handoff.', [
                'event' => 'message_governor.automation_allowed_during_handoff',
                'organization_id' => $intent->organizationId,
                'conversation_id' => $intent->conversationId,
                'whatsapp_instance_id' => $intent->whatsappInstanceId,
                'message_id' => $intent->messageId,
                'source' => $intent->source->value,
                'purpose' => $intent->purpose->value,
                'automation_state' => $decision->metadata['automation_state'],
                'policy_version' => $decision->policyVersion,
            ]);
        }
        $this->sender->send($message);
    }
}
