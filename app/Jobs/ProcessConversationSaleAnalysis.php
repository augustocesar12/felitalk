<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Services\AI\ConversationSaleContextAiService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessConversationSaleAnalysis implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    /**
     * @var array<int, int>
     */
    public array $backoff = [60, 300];

    public function __construct(
        public readonly int $conversationId,
        public readonly bool $force = false,
    ) {
    }

    public function handle(ConversationSaleContextAiService $saleContextAiService): void
    {
        $conversation = Conversation::query()
            ->with([
                'contact',
                'currentDepartment',
                'messages.senderUser',
                'messages.attachments.ocrResult',
                'attachments.ocrResult',
            ])
            ->find($this->conversationId);

        if (! $conversation) {
            return;
        }

        $saleContextAiService->analyzeAndStore($conversation, $this->force);
    }
}
