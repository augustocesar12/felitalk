<?php

namespace App\Jobs;

use App\Models\ConversationAttachment;
use App\Services\AI\ConversationAttachmentOcrService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessConversationAttachmentOcr implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    /**
     * @var array<int, int>
     */
    public array $backoff = [60, 300];

    public function __construct(
        public readonly int $attachmentId,
        public readonly bool $force = false,
    ) {
    }

    public function handle(ConversationAttachmentOcrService $ocrService): void
    {
        $attachment = ConversationAttachment::query()->find($this->attachmentId);

        if (! $attachment) {
            return;
        }

        $ocrService->process($attachment, $this->force);
    }
}
