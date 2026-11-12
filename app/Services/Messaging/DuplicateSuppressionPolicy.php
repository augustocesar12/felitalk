<?php

namespace App\Services\Messaging;

use App\Models\ConversationMessage;

final class DuplicateSuppressionPolicy implements GovernorPolicy
{
    public function evaluate(
        OutboundMessageIntent $intent,
        GovernorEvaluationContext $context,
    ): ?GovernorDecision {
        $windowSeconds = $this->windowSeconds($intent);
        if ($windowSeconds === null) {
            return null;
        }

        $fingerprint = $this->fingerprint($intent);
        $duplicate = ConversationMessage::query()
            ->where('organization_id', $intent->organizationId)
            ->where('whatsapp_instance_id', $intent->whatsappInstanceId)
            ->where('conversation_id', $intent->conversationId)
            ->where('deduplication_fingerprint', $fingerprint)
            ->where('id', '!=', $intent->messageId)
            ->whereIn('status', ['sending', 'sent', 'read'])
            ->where('created_at', '>=', now()->subSeconds($windowSeconds))
            ->latest('id')
            ->first(['id']);

        $metadata = [
            'fingerprint' => $fingerprint,
            'window_seconds' => $windowSeconds,
        ];
        if ($duplicate) {
            $metadata['duplicate_of_message_id'] = (int) $duplicate->id;

            return GovernorDecision::suppress(
                GovernorReasonCode::DuplicateWithinWindow,
                'v2-deterministic-dedup',
                $metadata,
            );
        }

        $context->metadata = array_merge($context->metadata, $metadata);

        return null;
    }

    private function windowSeconds(OutboundMessageIntent $intent): ?int
    {
        if ($intent->messageType !== CanonicalMessageType::Text
            || $intent->replyToMessageId !== null
            || filled($intent->replyToExternalMessageId)
            || ($intent->payload['deduplication_exempt'] ?? false)
            || ($intent->payload['is_retry'] ?? false)
            || in_array($intent->priority, [OutboundMessagePriority::Critical, OutboundMessagePriority::High], true)) {
            return null;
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
            'content' => $content,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
