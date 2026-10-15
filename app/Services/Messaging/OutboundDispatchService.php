<?php

namespace App\Services\Messaging;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

final class OutboundDispatchService
{
    public function __construct(
        private readonly MessageGovernor $governor,
        private readonly GovernorDecisionRecorder $decisions,
        private readonly OutboundMessageSender $sender,
        private readonly GovernorScopeResolver $scopes,
        private readonly DuplicateSuppressionPolicy $duplicates,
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

        $claimedSend = null;
        $atomicHandled = false;
        $duplicateMode = data_get($decision->metadata, 'governor_resolution.policies.duplicate_suppression');
        if ($duplicateMode === null) {
            $duplicateMode = $this->scopes->resolve($intent)
                ->policyMode(GovernorPolicyId::DuplicateSuppression)->value;
        }
        if ($decision->type === GovernorDecisionType::Allow
            && $duplicateMode === GovernorMode::Enforce->value
            && $this->duplicates->windowSeconds($intent) !== null) {
            [$decision, $claimedSend] = $this->evaluateAndClaimAtomically($message, $intent);
            if ($decision === null) {
                return;
            }
            $atomicHandled = true;
        } else {
            $this->decisions->record($message, $intent, $decision);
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
        if ($atomicHandled) {
            $claimedSend?->__invoke();

            return;
        }
        $this->sender->send($message);
    }

    /** @return array{?GovernorDecision, ?\Closure} */
    private function evaluateAndClaimAtomically(ConversationMessage $message, OutboundMessageIntent $intent): array
    {
        $startedAt = microtime(true);
        try {
            if (DB::getDriverName() === 'mysql' && DB::transactionLevel() > 0) {
                throw new LogicException('Atomic deduplication cannot dispatch inside a caller-owned transaction.');
            }
            return DB::transaction(function () use ($message, $intent, $startedAt): array {
                Conversation::query()
                    ->whereKey($intent->conversationId)
                    ->where('organization_id', $intent->organizationId)
                    ->lockForUpdate()
                    ->firstOrFail();
                Log::debug('Message Governor deduplication conversation lock acquired.', [
                    'event' => 'message_governor.dedup_lock_acquired',
                    'organization_id' => $intent->organizationId,
                    'conversation_id' => $intent->conversationId,
                    'whatsapp_instance_id' => $intent->whatsappInstanceId,
                    'message_id' => $intent->messageId,
                    'wait_ms' => round((microtime(true) - $startedAt) * 1000, 2),
                ]);
                $message->refresh();
                if ($message->status !== 'pending' || $message->deleted_at) {
                    return [null, null];
                }
                // The first worker commits its sending claim before the next
                // worker can evaluate the same conversation and fingerprint.
                $decision = $this->governor->evaluate($intent);
                $this->decisions->record($message, $intent, $decision);
                $complete = $decision->type === GovernorDecisionType::Suppress
                    ? null : $this->sender->claim($message);

                return [$decision, $complete];
            }, 1);
        } catch (Throwable $exception) {
            // Never fail open after an atomic acquisition failure: the provider
            // may already have received an equivalent message in another worker.
            Log::error('Message Governor atomic deduplication failed before provider dispatch.', [
                'event' => 'message_governor.dedup_atomic_failed',
                'organization_id' => $intent->organizationId,
                'conversation_id' => $intent->conversationId,
                'whatsapp_instance_id' => $intent->whatsappInstanceId,
                'message_id' => $intent->messageId,
                'exception' => $exception::class,
            ]);
            throw $exception;
        }
    }
}
