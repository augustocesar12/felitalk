<?php

namespace App\Services\Messaging\Adapters;

use App\Services\Messaging\CanonicalMessageType;
use App\Services\Messaging\InboundMessageDTO;
use App\Services\Messaging\MediaReference;
use App\Services\Messaging\MessagingProvider;
use App\Services\Messaging\OutboundMessageDTO;
use App\Services\Messaging\ProviderMessageResult;
use App\Services\WhatsApp\WhatsAppCloudApiService;
use InvalidArgumentException;

final readonly class MetaCloudApiAdapter implements MessagingProvider
{
    public function __construct(private WhatsAppCloudApiService $legacy) {}

    public function key(): string
    {
        return 'whatsapp_cloud_api';
    }

    public function parseInbound(array $payload): InboundMessageDTO
    {
        $legacy = $this->legacy->parseIncomingMessage($payload);
        $providerType = $payload['entry'][0]['changes'][0]['value']['messages'][0]['type'] ?? null;
        $canonicalType = CanonicalMessageType::fromProvider(is_string($providerType) ? $providerType : null);

        if ($canonicalType !== CanonicalMessageType::Unsupported) {
            $legacy['message_type'] = $canonicalType->value;
        }

        return InboundMessageDTO::fromLegacy($this->key(), $legacy);
    }

    public function shouldProcessInbound(InboundMessageDTO $message): bool
    {
        return $this->legacy->shouldProcessIncomingMessage($message->toLegacyArray());
    }

    public function send(OutboundMessageDTO $message): ProviderMessageResult
    {
        $interactive = is_array($message->metadata['interactive'] ?? null)
            ? $message->metadata['interactive']
            : null;
        $result = $message->media === null
            ? ($interactive !== null && ($interactive['type'] ?? null) === 'quick_reply'
                ? $this->legacy->sendQuickReplies(
                    $message->instance,
                    $message->recipientIdentity,
                    (string) ($interactive['body'] ?? $message->content),
                    (array) ($interactive['options'] ?? []),
                    $message->replyTo,
                )
                : $this->legacy->sendText(
                    $message->instance,
                    $message->recipientIdentity,
                    (string) $message->content,
                    $message->replyTo,
                ))
            : $this->legacy->sendAttachment(
                $message->instance,
                $message->recipientIdentity,
                $message->media->attachment ?? throw new InvalidArgumentException('Meta outbound media requires a persisted attachment.'),
                $message->content,
                $message->replyTo,
            );

        return ProviderMessageResult::fromLegacy($result);
    }

    public function download(MediaReference $media): ?string
    {
        if (! $media->instance || ! $media->inboundMessage) {
            throw new InvalidArgumentException('Inbound media download requires instance and message references.');
        }

        return $this->legacy->fetchInboundMediaBinary($media->instance, $media->inboundMessage);
    }
}
