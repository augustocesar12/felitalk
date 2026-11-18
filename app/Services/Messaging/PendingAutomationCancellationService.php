<?php

namespace App\Services\Messaging;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class PendingAutomationCancellationService
{
    public function __construct(
        private HumanPrecedencePolicy $humanPrecedence,
        private GovernorScopeResolver $scopes,
    ) {}

    public function cancelForHumanTakeover(Conversation $conversation): int
    {
        $cancelledMenus = ConversationMessage::query()
            ->where('organization_id', $conversation->organization_id)
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->where('status', 'pending')
            ->where('payload->source', 'department_selection')
            ->whereIn('payload->event_type', ['department_selection.prompted', 'department_selection.invalid'])
            ->update([
                'status' => 'suppressed',
                'governor_status' => GovernorStatus::Suppressed->value,
                'governor_reason_code' => GovernorReasonCode::HumanPrecedence->value,
                'governor_policy_version' => GovernorPolicyVersion::CURRENT,
                'governed_at' => now(),
            ]);

        $context = new GovernorEvaluationContext(
            $conversation->fresh(),
            ConversationAutomationState::HumanActive,
        );
        $cancelled = 0;

        ConversationMessage::query()
            ->with(['conversation.contact', 'conversation.whatsappInstance'])
            ->where('organization_id', $conversation->organization_id)
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->where('status', 'pending')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->each(function (ConversationMessage $message) use ($context, &$cancelled): void {
                try {
                    $intent = OutboundMessageIntent::fromMessage($message);
                    if ($this->scopes->resolve($intent)->policyMode(GovernorPolicyId::HumanPrecedence) !== GovernorMode::Enforce) {
                        return;
                    }
                    $decision = $this->humanPrecedence->evaluate($intent, $context);
                    if ($decision?->type !== GovernorDecisionType::Suppress
                        || $decision->reason !== GovernorReasonCode::HumanPrecedence) {
                        return;
                    }

                    $updated = ConversationMessage::query()
                        ->whereKey($message->id)
                        ->where('organization_id', $intent->organizationId)
                        ->where('conversation_id', $intent->conversationId)
                        ->where('status', 'pending')
                        ->whereNull('deleted_at')
                        ->update([
                            'status' => 'suppressed',
                            'governor_status' => GovernorStatus::Suppressed->value,
                            'governor_reason_code' => $decision->reason->value,
                            'governor_policy_version' => $decision->policyVersion,
                            'governed_at' => now(),
                        ]);
                    $cancelled += $updated;
                } catch (Throwable $exception) {
                    Log::warning('Pending automation could not be evaluated during human takeover.', [
                        'event' => 'message_governor.pending_cancellation_failed',
                        'organization_id' => $message->organization_id,
                        'conversation_id' => $message->conversation_id,
                        'message_id' => $message->id,
                        'exception' => $exception::class,
                    ]);
                }
            });

        Log::info('Pending outbound automation evaluated after human takeover.', [
            'event' => 'message_governor.pending_automation_cancelled',
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'cancelled_count' => $cancelled + $cancelledMenus,
            'reason' => GovernorReasonCode::HumanPrecedence->value,
            'policy_version' => GovernorPolicyVersion::CURRENT,
        ]);

        return $cancelled + $cancelledMenus;
    }
}
