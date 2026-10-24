<?php

namespace App\Services\Messaging;

use App\Models\ConversationMessage;

final class DuplicateSuppressionPolicy implements GovernorPolicy
{
    public function __construct(private readonly ContextualMessageIdentity $identities) {}

    public function evaluate(
        OutboundMessageIntent $intent,
        GovernorEvaluationContext $context,
    ): ?GovernorDecision {
        $windowSeconds = $this->windowSeconds($intent);
        if ($windowSeconds === null) {
            $context->metadata['policy_exemptions']['duplicate_suppression'] = match (true) {
                $intent->messageType !== CanonicalMessageType::Text => 'non_text_message',
                $intent->replyToMessageId !== null || filled($intent->replyToExternalMessageId) => 'quoted_reply',
                ($intent->payload['is_retry'] ?? false) => 'same_intent_retry',
                default => 'no_configured_window',
            };

            return null;
        }

        if ($obsolete = $this->evaluateContext($intent, $context)) {
            return $obsolete;
        }

        $fingerprint = $this->fingerprint($intent);
        $query = ConversationMessage::query()
            ->where('organization_id', $intent->organizationId)
            ->where('whatsapp_instance_id', $intent->whatsappInstanceId)
            ->where('conversation_id', $intent->conversationId)
            ->where('deduplication_fingerprint', $fingerprint)
            ->where('id', '!=', $intent->messageId)
            ->whereIn('status', ['sending', 'sent', 'read'])
            ->where('created_at', '>=', now()->subSeconds($windowSeconds));
        if ($context->duplicateMode === GovernorMode::Enforce) {
            // Shadow fingerprints remain useful for simulation, but can never
            // reserve an effective send after a mode transition.
            $query->where(function ($query): void {
                $path = 'payload->governor_resolution->policies->duplicate_suppression';
                $query->whereNull($path)->orWhere($path, '!=', GovernorMode::Shadow->value);
            });
        }
        // Any equivalent reserved/sent intent is sufficient. Ordering by ID can
        // make MySQL scan the entire instance backwards instead of using the
        // selective fingerprint index on large legacy message tables.
        $duplicate = $query->first(['id']);

        $metadata = [
            'fingerprint' => $fingerprint,
            'window_seconds' => $windowSeconds,
        ];
        if ($duplicate) {
            $metadata['duplicate_of_message_id'] = (int) $duplicate->id;

            return GovernorDecision::suppress(
                GovernorReasonCode::DuplicateWithinWindow,
                $this->identities->forIntent($intent) !== null ? GovernorPolicyVersion::CURRENT : 'v2-deterministic-dedup',
                $metadata,
            );
        }

        $context->metadata = array_merge($context->metadata, $metadata);

        return null;
    }

    public function windowSeconds(OutboundMessageIntent $intent): ?int
    {
        if ($intent->messageType !== CanonicalMessageType::Text
            || $intent->replyToMessageId !== null
            || filled($intent->replyToExternalMessageId)
            || ($intent->payload['is_retry'] ?? false)) {
            return null;
        }

        if ($this->identities->forIntent($intent) !== null) {
            return max(1, (int) config('message_governor.deduplication.contextual_window_seconds', 120));
        }

        $configured = config(sprintf(
            'message_governor.deduplication.windows.%s.%s',
            $intent->source->value,
            $intent->purpose->value,
        ));

        return is_numeric($configured) && (int) $configured > 0
            ? (int) $configured
            : null;
    }

    public function evaluateContext(OutboundMessageIntent $intent, GovernorEvaluationContext $context): ?GovernorDecision
    {
        if ($this->identities->isObsolete($intent, $context->conversation)) {
            return GovernorDecision::suppress(GovernorReasonCode::ContextObsolete, GovernorPolicyVersion::CURRENT,
                ['contextual_family' => $this->identities->forIntent($intent)['family']]);
        }

        return null;
    }

    private function fingerprint(OutboundMessageIntent $intent): string
    {
        $content = str_replace(["\r\n", "\r"], "\n", trim((string) $intent->content));

        return hash('sha256', json_encode([
            'organization_id' => $intent->organizationId,
            'conversation_id' => $intent->conversationId,
            'whatsapp_instance_id' => $intent->whatsappInstanceId,
            'destination' => trim($intent->destination),
            'source' => $intent->source->value,
            'purpose' => $intent->purpose->value,
            'message_type' => $intent->messageType->value,
            'content' => $this->identities->forIntent($intent) ?? $content,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
