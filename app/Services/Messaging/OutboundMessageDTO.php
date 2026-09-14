<?php

namespace App\Services\Messaging;

use App\Models\ConversationMessage;
use App\Models\WhatsappInstance;

final readonly class OutboundMessageDTO
{
    public function __construct(
        public int $tenantId,
        public string $provider,
        public WhatsappInstance $instance,
        public string $channel,
        public string $recipientIdentity,
        public CanonicalMessageType $type,
        public ?string $content,
        public ?MediaReference $media = null,
        public ?string $conversationReference = null,
        public ?string $replyTo = null,
        public array $metadata = [],
    ) {}

    public static function fromMessage(
        ConversationMessage $message,
        WhatsappInstance $instance,
        string $recipient,
        ?MediaReference $media = null,
    ): self {
        return new self(
            tenantId: (int) $message->organization_id,
            provider: (string) $instance->provider,
            instance: $instance,
            channel: 'whatsapp',
            recipientIdentity: $recipient,
            type: CanonicalMessageType::fromProvider($message->message_type),
            content: $message->body,
            media: $media,
            conversationReference: (string) $message->conversation_id,
            replyTo: $message->payload['reply_to'] ?? null,
            metadata: ['message_id' => $message->id],
        );
    }
}
