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
                'payment_id' => data_get($message->payload, 'payment_id'),
                'appointment_id' => data_get($message->payload, 'appointment_id'),
                'incoming_message_id' => data_get($message->payload, 'incoming_message_id'),
                'contextual_identity' => data_get($message->payload, 'contextual_identity'),
                'has_media' => $message->message_type !== 'text',
                // Only the internal closing-message producer may request this
                // narrow operational exception; payload flags alone are not authority.
                'human_precedence_exempt' => $message->outbound_source === OutboundMessageSource::System->value
                    && $message->outbound_purpose === OutboundMessagePurpose::Status->value
                    && data_get($message->payload, 'source') === 'conversation_closure'
                    && data_get($message->payload, 'human_precedence_exempt') === true,
                'is_retry' => (int) data_get($message->payload, 'retry_count', 0) > 0,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }

    public function hasVerifiedTransactionalPurpose(): bool
    {
        if ($this->purpose !== OutboundMessagePurpose::Transactional
            || $this->source !== OutboundMessageSource::Automation) {
            return false;
        }

        $origin = $this->payload['legacy_source'] ?? null;
        if ($origin === 'erpro_appointment') {
            return ($this->payload['event_type'] ?? null) === 'appointment.confirmed'
                && filter_var($this->payload['appointment_id'] ?? null, FILTER_VALIDATE_INT) !== false
                && (int) $this->payload['appointment_id'] > 0;
        }
        if ($origin === 'payment_flow') {
            $eventType = $this->payload['event_type'] ?? null;

            // The payment flow also labels form prompts and invalid answers as
            // transactional. Only its actual charge/confirmation notices may
            // continue through a human handoff.
            return in_array($eventType, [
                'payment.confirmed',
                'payment.checkout_link_sent',
                'payment.pix_copy_paste_sent',
                'payment.pix_info_sent',
                'payment.existing_pending',
                'payment.existing_resent',
                'payment.flow.charge_failed',
            ], true);
        }

        return in_array($origin, ['payment_qr', 'payment_receipt'], true)
            && filter_var($this->payload['payment_id'] ?? null, FILTER_VALIDATE_INT) !== false
            && (int) $this->payload['payment_id'] > 0;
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
