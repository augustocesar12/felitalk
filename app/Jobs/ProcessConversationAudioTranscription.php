<?php

namespace App\Jobs;

use App\Models\ConversationAttachment;
use App\Services\AI\ConversationAudioTranscriptionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessConversationAudioTranscription implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [60, 300, 900];

    public function __construct(
        public readonly int $attachmentId,
        public readonly bool $force = false,
    ) {}

    public function handle(ConversationAudioTranscriptionService $service): void
    {
        $attachment = ConversationAttachment::query()->find($this->attachmentId);

        if ($attachment) {
            $service->process($attachment, $this->force);
        }
    }
}
