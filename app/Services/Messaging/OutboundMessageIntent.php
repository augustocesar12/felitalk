<?php

namespace App\Services\Messaging;

use App\Models\ConversationMessage;
use InvalidArgumentException;

final readonly class OutboundMessageIntent
{
    public function __construct(
        public int $organizationId,
        public int $conversationId,
        public int $whatsappInstanceId,
        public int $messageId,
        public string $destination,
        public CanonicalMessageType $messageType,
        public OutboundMessageSource $source,
        public OutboundMessagePurpose $purpose,
        public OutboundMessagePriority $priority,
        public ?ConversationCooldownKey $cooldownKey = null,
        public ?int $cooldownSeconds = null,
        public ?string $content = null,
        public ?int $replyToMessageId = null,
        public ?string $replyToExternalMessageId = null,
        public array $payload = [],
    ) {}

    public static function fromMessage(ConversationMessage $message): self
    {
        $message->loadMissing('conversation.contact', 'conversation.whatsappInstance');
        $conversation = $message->conversation;
        $instance = $conversation?->whatsappInstance;
        $destination = trim((string) ($conversation?->contact?->phone ?? $message->contact_phone));

        if (! $conversation || ! $instance || $destination === ''
            || (int) $conversation->organization_id !== (int) $message->organization_id
            || (int) $instance->organization_id !== (int) $message->organization_id) {
            throw new InvalidArgumentException('The outbound message does not have a valid tenant-scoped destination.');
        }

        return new self(
            organizationId: (int) $message->organization_id,
            conversationId: (int) $message->conversation_id,
            whatsappInstanceId: (int) $message->whatsapp_instance_id,
            messageId: (int) $message->id,
            destination: $destination,
            messageType: CanonicalMessageType::fromProvider($message->message_type),
            source: self::sourceFor($message),
            purpose: self::purposeFor($message),
            priority: OutboundMessagePriority::tryFrom((string) $message->outbound_priority)
                ?? OutboundMessagePriority::Normal,
            cooldownKey: ConversationCooldownKey::tryFrom((string) data_get($message->payload, 'cooldown_key')),
            cooldownSeconds: is_numeric(data_get($message->payload, 'cooldown_seconds'))
                ? (int) data_get($message->payload, 'cooldown_seconds')
                : null,
            content: $message->body,
            replyToMessageId: $message->reply_to_message_id ? (int) $message->reply_to_message_id : null,
            replyToExternalMessageId: $message->reply_to_external_message_id,
            payload: array_filter([
                'legacy_source' => data_get($message->payload, 'source'),
                'event_type' => data_get($message->payload, 'event_type'),
                'has_media' => $message->message_type !== 'text',
                'deduplication_exempt' => (bool) data_get($message->payload, 'deduplication_exempt', false),
                'human_precedence_exempt' => (bool) data_get($message->payload, 'human_precedence_exempt', false),
                'is_retry' => (int) data_get($message->payload, 'retry_count', 0) > 0,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }

    private static function sourceFor(ConversationMessage $message): OutboundMessageSource
    {
        $explicit = OutboundMessageSource::tryFrom((string) $message->outbound_source);
        if ($explicit) {
            return $explicit;
        }

        // Compatibility only for historical pending records created before the
        // Governor columns existed. New producers must propagate an explicit source.
        if ($message->sender_type === 'attendant') {
            return OutboundMessageSource::Human;
        }

        return match (data_get($message->payload, 'source')) {
            'integration' => OutboundMessageSource::Integration,
            'automation_rule' => OutboundMessageSource::Automation,
            'auto_reply' => OutboundMessageSource::Bot,
            default => OutboundMessageSource::System,
        };
    }

    private static function purposeFor(ConversationMessage $message): OutboundMessagePurpose
    {
        return OutboundMessagePurpose::tryFrom((string) $message->outbound_purpose)
            ?? OutboundMessagePurpose::Conversation;
    }
}
