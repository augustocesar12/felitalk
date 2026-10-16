<?php

namespace App\Services\Messaging;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use Illuminate\Database\Eloquent\Builder;

final class ConversationCooldownPolicy implements GovernorPolicy
{
    public function evaluate(
        OutboundMessageIntent $intent,
        GovernorEvaluationContext $context,
    ): ?GovernorDecision {
        if (! $this->appliesTo($intent)) {
            $context->metadata['policy_exemptions']['cooldown'] = match (true) {
                ! config('message_governor.cooldown.enabled', false) => 'cooldown_disabled',
                $intent->cooldownKey === null => 'no_cooldown_key',
                $intent->source === OutboundMessageSource::Human => 'human_sender',
                $intent->hasVerifiedTransactionalPurpose() => 'verified_payment_transaction',
                ($intent->payload['is_retry'] ?? false) => 'same_intent_retry',
                default => 'no_configured_window',
            };

            return null;
        }

        $windowSeconds = $this->windowSeconds($intent);
        $lastAllowed = $this->lastAttempt(
            $context->conversation,
            $intent->cooldownKey,
            $windowSeconds,
            $intent->messageId,
        );
        if (! $lastAllowed) {
            return null;
        }

        return GovernorDecision::suppress(
            GovernorReasonCode::CooldownActive,
            GovernorPolicyVersion::CURRENT,
            [
                'cooldown_key' => $intent->cooldownKey->value,
                'last_allowed_at' => $lastAllowed->created_at?->toISOString(),
                'window_seconds' => $windowSeconds,
                'cooldown_of_message_id' => (int) $lastAllowed->id,
            ],
        );
    }

    public function appliesTo(OutboundMessageIntent $intent): bool
    {
        if (! config('message_governor.cooldown.enabled', false)
            || $intent->cooldownKey === null
            || $intent->source === OutboundMessageSource::Human
            || $intent->hasVerifiedTransactionalPurpose()
            || ($intent->payload['is_retry'] ?? false)) {
            return false;
        }

        return $this->windowSeconds($intent) > 0;
    }

    public function isActive(
        Conversation $conversation,
        ConversationCooldownKey $key,
        int $windowSeconds,
        ?int $excludeMessageId = null,
    ): bool {
        return $windowSeconds > 0
            && $this->lastAttempt($conversation, $key, $windowSeconds, $excludeMessageId) !== null;
    }

    private function windowSeconds(OutboundMessageIntent $intent): int
    {
        if ($intent->cooldownSeconds !== null) {
            return max(0, $intent->cooldownSeconds);
        }

        return max(0, (int) config(
            'message_governor.cooldown.windows.'.$intent->cooldownKey?->value,
            0,
        ));
    }

    private function lastAttempt(
        Conversation $conversation,
        ConversationCooldownKey $key,
        int $windowSeconds,
        ?int $excludeMessageId,
    ): ?ConversationMessage {
        return ConversationMessage::query()
            ->where('organization_id', $conversation->organization_id)
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->whereNull('deleted_at')
            ->when($excludeMessageId !== null, fn (Builder $query) => $query->where('id', '!=', $excludeMessageId))
            ->where('created_at', '>=', now()->subSeconds($windowSeconds))
            ->where(function (Builder $query) use ($key): void {
                $query->where('payload->cooldown_key', $key->value);

                // Compatibility for attempts persisted before canonical cooldown keys.
                if ($key === ConversationCooldownKey::AutoReply) {
                    $query->orWhereIn('payload->source', ['auto_reply', 'department_selection']);
                }
            })
            ->where(function (Builder $query): void {
                $query->whereNull('governor_status')
                    ->orWhere('governor_status', '!=', GovernorStatus::Suppressed->value);
            })
            ->where(function (Builder $query): void {
                $query->where('status', '!=', 'pending')
                    ->orWhere('governor_status', GovernorStatus::Allowed->value);
            })
            ->latest('id')
            ->first(['id', 'created_at']);
    }
}
