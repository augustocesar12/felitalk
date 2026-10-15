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

        foreach ($decision->metadata['shadow_decisions'] ?? [] as $shadow) {
            Log::notice('Message Governor shadow policy would suppress this outbound message.', [
                'event' => 'message_governor.shadow_decision',
                'organization_id' => $intent->organizationId,
                'conversation_id' => $intent->conversationId,
                'whatsapp_instance_id' => $intent->whatsappInstanceId,
                'message_id' => $intent->messageId,
                'source' => $intent->source->value,
                'purpose' => $intent->purpose->value,
                'policy' => $shadow['policy'],
                'mode' => GovernorMode::Shadow->value,
                'would_decision' => GovernorDecisionType::Suppress->value,
                'reason' => $shadow['reason'],
                'governor_policy_version' => $shadow['policy_version'],
                'configuration' => $decision->metadata['governor_resolution'] ?? null,
            ]);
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
                'configuration' => $decision->metadata['governor_resolution'] ?? null,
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
