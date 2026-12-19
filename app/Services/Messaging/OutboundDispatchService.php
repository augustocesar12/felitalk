<?php

namespace App\Services\Messaging;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Services\WhatsApp\ExternalWhatsAppMessageService;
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
        private readonly HumanPrecedencePolicy $humanPrecedence,
        private readonly ConversationCooldownPolicy $cooldowns,
        private readonly AntiLoopPolicy $antiLoop,
    ) {}

    public function dispatch(ConversationMessage $message): void
    {
        $message->refresh();
        if ($message->status !== 'pending' || $message->deleted_at) {
            return;
        }

        $previousFailure = data_get($message->payload, 'governor_failure.attempts');
        if ($previousFailure !== null
            && (int) $previousFailure >= max(1, (int) config('message_governor.retry.max_attempts', 2))) {
            throw new LogicException('Message Governor evaluation attempts exhausted; operator review required.');
        }

        $intent = OutboundMessageIntent::fromMessage($message);
        if ($intent->source !== OutboundMessageSource::Human
            && ExternalWhatsAppMessageService::humanHandoffActive($message->conversation()->first())) {
            $message->forceFill([
                'status' => 'suppressed',
                'governor_status' => GovernorStatus::Suppressed->value,
                'governor_reason_code' => GovernorReasonCode::HumanPrecedence->value,
                'governor_policy_version' => GovernorPolicyVersion::CURRENT,
                'governed_at' => now(),
            ])->save();

            return;
        }


        try {
            $decision = $this->governor->evaluate($intent);
        } catch (Throwable $exception) {
            $scope = $this->scopes->resolve($intent);
            $hold = $this->mustHoldForFailure($intent, $scope);
            Log::error('Message Governor evaluation failed.', [
                'event' => 'message_governor.evaluation_failed',
                'organization_id' => $intent->organizationId,
                'conversation_id' => $intent->conversationId,
                'whatsapp_instance_id' => $intent->whatsappInstanceId,
                'message_id' => $intent->messageId,
                'source' => $intent->source->value,
                'purpose' => $intent->purpose->value,
                'exception' => $exception::class,
                'resolution_status' => $scope->resolutionStatus,
                'held' => $hold,
            ]);
            if ($hold) {
                $this->recordFailure($message, $intent, 'policy_evaluation_failed');
                throw $exception;
            }
            $decision = GovernorDecision::allow(
                $scope->mode === GovernorMode::Shadow || (! config('message_governor.enabled') && config('message_governor.shadow_enabled'))
                    ? GovernorReasonCode::ShadowEvaluationFailed : GovernorReasonCode::PolicyEvaluationFailed,
                PassThroughMessageGovernor::POLICY_VERSION,
                ['governor_resolution' => $scope->metadata()],
            );
        }

        $resolutionStatus = data_get($decision->metadata, 'governor_resolution.resolution_status');
        if (in_array($resolutionStatus, ['invalid_configuration', 'read_failed', 'invalid_identity'], true)
            && $this->mustHoldForFailure($intent, $this->scopes->resolve($intent), true)) {
            $this->recordFailure($message, $intent, 'scope_resolution_failed');
            throw new LogicException('Message Governor scope could not be resolved safely.');
        }

        $claimedSend = null;
        $atomicHandled = false;
        $duplicateMode = data_get($decision->metadata, 'governor_resolution.policies.duplicate_suppression');
        if ($duplicateMode === null) {
            $duplicateMode = $this->scopes->resolve($intent)
                ->policyMode(GovernorPolicyId::DuplicateSuppression)->value;
        }
        $antiLoopEnforced = $this->scopes->resolve($intent)->policyMode(GovernorPolicyId::AntiLoop) === GovernorMode::Enforce
            && $this->antiLoop->appliesTo($intent);
        if ($antiLoopEnforced || ($decision->type === GovernorDecisionType::Allow
            && $duplicateMode === GovernorMode::Enforce->value
            && $this->duplicates->windowSeconds($intent) !== null)) {
            [$decision, $claimedSend] = $this->evaluateAndClaimAtomically($message, $intent);
            if ($decision === null) {
                return;
            }
            $atomicHandled = true;
        } else {
            try {
                $this->decisions->record($message, $intent, $decision);
            } catch (Throwable $exception) {
                $this->recordFailure($message, $intent, 'decision_persistence_failed');
                throw $exception;
            }
        }

        if ($previousFailure !== null) {
            Log::notice('Message Governor evaluation recovered.', [
                'event' => 'message_governor.evaluation_recovered',
                'organization_id' => $intent->organizationId,
                'conversation_id' => $intent->conversationId,
                'whatsapp_instance_id' => $intent->whatsappInstanceId,
                'message_id' => $intent->messageId,
                'attempts_before_recovery' => (int) $previousFailure,
            ]);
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
                ...($shadow['policy'] === GovernorPolicyId::AntiLoop->value && isset($decision->metadata['anti_loop_context'])
                    ? ['anti_loop_context' => $decision->metadata['anti_loop_context']] : []),
                'configuration' => $decision->metadata['governor_resolution'] ?? null,
            ]);
        }

        if ($decision->type === GovernorDecisionType::Suppress) {
            Log::notice('Outbound message suppressed by the Governor.', [
                'event' => match ($decision->reason) {
                    GovernorReasonCode::HumanPrecedence => 'message_governor.human_precedence_suppressed',
                    GovernorReasonCode::CooldownActive => 'message_governor.cooldown_suppressed',
                    GovernorReasonCode::DuplicateWithinWindow => 'message_governor.duplicate_prevented',
                    GovernorReasonCode::AntiLoopDetected => 'message_governor.anti_loop_detected',
                    GovernorReasonCode::AntiLoopPaused => 'message_governor.anti_loop_paused',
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
                'anti_loop_until' => data_get($message->payload, 'governor_anti_loop.until'),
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
            $this->recordFailure($message, $intent, 'atomic_evaluation_failed');
            throw $exception;
        }
    }

    private function mustHoldForFailure(
        OutboundMessageIntent $intent,
        GovernorScopeResolution $scope,
        bool $originalResolutionFailed = false,
    ): bool {
        if ($scope->resolutionStatus === 'invalid_identity') {
            return true;
        }
        if (! config('message_governor.enabled', false) || $scope->resolutionStatus === 'explicit_off'
            || (! $originalResolutionFailed && $scope->resolutionStatus === 'absent_configuration')) {
            return false;
        }
        if (! $originalResolutionFailed && $scope->mode === GovernorMode::Shadow) {
            return false;
        }
        if ($intent->source === OutboundMessageSource::Human) {
            return false;
        }
        $unknownScope = $originalResolutionFailed
            || in_array($scope->resolutionStatus, ['invalid_configuration', 'read_failed'], true);

        return (($unknownScope || $scope->policyMode(GovernorPolicyId::DuplicateSuppression) === GovernorMode::Enforce)
                && $this->duplicates->windowSeconds($intent) !== null)
            || (($unknownScope || $scope->policyMode(GovernorPolicyId::Cooldown) === GovernorMode::Enforce)
                && $this->cooldowns->appliesTo($intent))
            || (($unknownScope || $scope->policyMode(GovernorPolicyId::HumanPrecedence) === GovernorMode::Enforce)
                && $this->humanPrecedence->appliesTo($intent))
            || (($unknownScope && config('message_governor.anti_loop.mode') === 'enforce'
                    || $scope->policyMode(GovernorPolicyId::AntiLoop) === GovernorMode::Enforce)
                && $this->antiLoop->appliesTo($intent));
    }

    private function recordFailure(ConversationMessage $message, OutboundMessageIntent $intent, string $stage): void
    {
        $message->refresh();
        if ($message->status !== 'pending' || $message->deleted_at) {
            return;
        }
        $payload = $message->payload ?? [];
        $attempts = ((int) data_get($payload, 'governor_failure.attempts', 0)) + 1;
        $maximum = max(1, (int) config('message_governor.retry.max_attempts', 2));
        $payload['governor_failure'] = [
            'attempts' => $attempts,
            'max_attempts' => $maximum,
            'stage' => $stage,
            'last_failed_at' => now()->toISOString(),
        ];
        $updated = ConversationMessage::query()
            ->whereKey($message->id)->where('organization_id', $intent->organizationId)
            ->where('conversation_id', $intent->conversationId)
            ->where('whatsapp_instance_id', $intent->whatsappInstanceId)
            ->where('status', 'pending')->whereNull('deleted_at')
            ->update([
                'governor_status' => GovernorStatus::EvaluationFailed->value,
                'governor_reason_code' => $attempts >= $maximum
                    ? GovernorReasonCode::PolicyEvaluationExhausted->value
                    : GovernorReasonCode::PolicyEvaluationFailed->value,
                'governed_at' => now(),
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ]);
        if ($updated !== 1) {
            throw new LogicException('Pre-provider Governor failure could not be recorded safely.');
        }
        Log::warning('Message Governor pre-provider failure held.', [
            'event' => $attempts >= $maximum ? 'message_governor.attempts_exhausted' : 'message_governor.pre_provider_failed',
            'organization_id' => $intent->organizationId,
            'conversation_id' => $intent->conversationId,
            'whatsapp_instance_id' => $intent->whatsappInstanceId,
            'message_id' => $intent->messageId,
            'stage' => $stage,
            'attempts' => $attempts,
        ]);
    }
}
