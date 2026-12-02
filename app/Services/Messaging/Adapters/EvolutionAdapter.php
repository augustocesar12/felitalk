<?php

namespace App\Services\Messaging\Adapters;

use App\Services\Messaging\InboundMessageDTO;
use App\Services\Messaging\MediaReference;
use App\Services\Messaging\MessagingProvider;
use App\Services\Messaging\OutboundMessageDTO;
use App\Services\Messaging\ProviderMessageResult;
use App\Services\WhatsApp\EvolutionGoService;
use InvalidArgumentException;

final readonly class EvolutionAdapter implements MessagingProvider
{
    public function __construct(private EvolutionGoService $legacy) {}

    public function key(): string
    {
        return 'evolution_go';
    }

    public function parseInbound(array $payload): InboundMessageDTO
    {
        return InboundMessageDTO::fromLegacy($this->key(), $this->legacy->parseIncomingMessage($payload));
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
        $interactiveEnabled = (bool) data_get($message->instance->settings, 'interactive_buttons_enabled', true);
        $result = $message->media === null
            ? ($interactiveEnabled && $interactive !== null && ($interactive['type'] ?? null) === 'quick_reply'
                ? $this->legacy->sendQuickReplies(
                    $message->instance,
                    $message->recipientIdentity,
                    (string) ($interactive['body'] ?? $message->content),
                    (array) ($interactive['options'] ?? []),
                    $message->replyTo,
                    $message->metadata['reply_participant'] ?? null,
                )
                : $this->legacy->sendText(
                    $message->instance,
                    $message->recipientIdentity,
                    (string) $message->content,
                    $message->replyTo,
                    $message->metadata['reply_participant'] ?? null,
                    $message->metadata['reply_body'] ?? null,
                ))
            : $this->legacy->sendAttachment(
                $message->instance,
                $message->recipientIdentity,
                $message->media->attachment ?? throw new InvalidArgumentException('Evolution outbound media requires a persisted attachment.'),
                $message->content,
                $message->replyTo,
                $message->metadata['reply_participant'] ?? null,
                $message->metadata['reply_body'] ?? null,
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
