<?php

namespace App\Services\Messaging;

interface MessagingProvider
{
    public function key(): string;

    public function parseInbound(array $payload): InboundMessageDTO;

    public function shouldProcessInbound(InboundMessageDTO $message): bool;

    public function send(OutboundMessageDTO $message): ProviderMessageResult;

    public function download(MediaReference $media): ?string;
}
