<?php

namespace App\Jobs;

use App\Models\ConversationMessage;
use App\Services\WhatsApp\OutboundMessageRetryService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RetryWhatsappOutboundMessage implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $messageId,
    ) {
    }

    public function handle(OutboundMessageRetryService $retryService): void
    {
        $message = ConversationMessage::query()->find($this->messageId);

        if (! $message) {
            return;
        }

        $retryService->processRetry($message);
    }
}
