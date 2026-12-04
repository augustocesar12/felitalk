<?php

namespace App\Jobs;

use App\Models\ConversationAttachment;
use App\Models\ConversationAttachmentTranscription;
use App\Services\AI\ConversationAudioTranscriptionService;
use App\Services\Scheduling\GuidedAudioInput;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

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
    ) {
        $queue = trim((string) config('services.openai.transcription_queue', 'transcriptions'));

        $this->onQueue($queue !== '' ? $queue : 'transcriptions');
    }

    public function handle(ConversationAudioTranscriptionService $service): void
    {
        Log::channel('transcriptions')->info('Audio transcription job started.', [
            'attachment_id' => $this->attachmentId,
            'force' => $this->force,
            'attempt' => $this->attempts(),
            'queue_connection' => config('queue.default'),
            'queue' => $this->queue,
        ]);

        $attachment = ConversationAttachment::query()->find($this->attachmentId);

        if (! $attachment) {
            Log::channel('transcriptions')->warning('Audio transcription job stopped: attachment not found.', [
                'attachment_id' => $this->attachmentId,
                'attempt' => $this->attempts(),
            ]);

            return;
        }

        $result = $service->process($attachment, $this->force);

        if (! $this->force) {
            app(GuidedAudioInput::class)->publish($result);
        }

        Log::channel('transcriptions')->info('Audio transcription job finished.', [
            'attachment_id' => $this->attachmentId,
            'transcription_id' => $result->id,
            'status' => $result->status,
            'attempt' => $this->attempts(),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        ConversationAttachmentTranscription::query()
            ->where('conversation_attachment_id', $this->attachmentId)
            ->whereIn('status', [
                ConversationAttachmentTranscription::STATUS_PENDING,
                ConversationAttachmentTranscription::STATUS_PROCESSING,
            ])
            ->update([
                'status' => ConversationAttachmentTranscription::STATUS_FAILED,
                'error_message' => 'O job de transcricao falhou antes de concluir.',
                'processed_at' => now(),
                'updated_at' => now(),
            ]);

        Log::channel('transcriptions')->error('Audio transcription job failed permanently.', [
            'attachment_id' => $this->attachmentId,
            'force' => $this->force,
            'exception' => $exception?->getMessage(),
        ]);
    }
}
