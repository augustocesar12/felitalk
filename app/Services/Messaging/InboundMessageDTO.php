<?php

namespace App\Services\Messaging;

use Carbon\CarbonInterface;

final readonly class InboundMessageDTO
{
    public function __construct(
        public string $provider,
        public ?string $providerInstance,
        public ?string $providerMessageId,
        public string $channel,
        public string $identity,
        public CanonicalMessageType $type,
        public ?string $content,
        public ?MediaReference $media,
        public CarbonInterface $occurredAt,
        public ?int $tenantId = null,
        public ?string $conversationReference = null,
        public ?string $replyTo = null,
        public array $metadata = [],
        private array $legacy = [],
    ) {}

    public static function fromLegacy(string $provider, array $data): self
    {
        $type = CanonicalMessageType::fromProvider($data['message_type'] ?? null);

        return new self(
            provider: $provider,
            providerInstance: $data['instance_key'] ?? $data['phone_number_id'] ?? null,
            providerMessageId: $data['external_message_id'] ?? null,
            channel: 'whatsapp',
            identity: (string) ($data['phone'] ?? ''),
            type: $type,
            content: isset($data['body']) ? (string) $data['body'] : null,
            media: filled($data['media_url'] ?? null) ? new MediaReference(
                providerMediaId: $provider === 'whatsapp_cloud_api' ? (string) $data['media_url'] : null,
                url: $provider !== 'whatsapp_cloud_api' ? (string) $data['media_url'] : null,
                mimeType: $data['media_mime_type'] ?? null,
            ) : null,
            occurredAt: $data['received_at'] ?? now(),
            replyTo: $data['reply_to_external_message_id'] ?? null,
            metadata: array_filter([
                'event_name' => $data['event_name'] ?? null,
                'instance_name' => $data['instance_name'] ?? null,
                'contact_name' => $data['name'] ?? null,
                'provider_jid' => $data['provider_jid'] ?? null,
                'from_me' => $data['from_me'] ?? false,
                'is_group' => $data['is_group'] ?? false,
                'is_channel' => $data['is_channel'] ?? false,
                'is_broadcast' => $data['is_broadcast'] ?? false,
                'reply_to_participant' => $data['reply_to_participant'] ?? null,
                'reply_to_body' => $data['reply_to_body'] ?? null,
            ], static fn (mixed $value): bool => $value !== null),
            legacy: $data,
        );
    }

    /** @return array<string, mixed> */
    public function toLegacyArray(): array
    {
        $legacy = $this->legacy;
        $legacy['external_message_id'] = $this->providerMessageId;
        $legacy['phone'] = $this->identity;
        $legacy['body'] = $this->content;
        $legacy['message_type'] = $this->type->legacyValue();
        $legacy['media_url'] = $this->media?->providerMediaId ?? $this->media?->url;
        $legacy['media_mime_type'] = $this->media?->mimeType;
        $legacy['received_at'] = $this->occurredAt;
        $legacy['reply_to_external_message_id'] = $this->replyTo;
        $legacy['reply_to_participant'] = $this->metadata['reply_to_participant'] ?? null;
        $legacy['reply_to_body'] = $this->metadata['reply_to_body'] ?? null;

        return $legacy;
    }
}
