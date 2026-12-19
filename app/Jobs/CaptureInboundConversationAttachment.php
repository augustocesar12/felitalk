<?php

namespace App\Jobs;

use App\Exceptions\StorageQuotaExceededException;
use App\Models\ConversationMessage;
use App\Services\Messaging\MessagingAccessPolicy;
use App\Services\WhatsApp\ConversationAttachmentService;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class CaptureInboundConversationAttachment implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 180;

    public bool $failOnTimeout = true;

    public array $backoff = [15, 60, 180];

    public function __construct(public readonly int $messageId, public readonly int $organizationId)
    {
        $this->onQueue('default');
    }

    public function handle(ConversationAttachmentService $service, TenantContext $tenantContext): void
    {
        $tenantContext->run($this->organizationId, function () use ($service): void {
            $message = ConversationMessage::query()
                ->where('organization_id', $this->organizationId)
                ->whereHas('conversation', fn ($query) => $query->where('organization_id', $this->organizationId))
                ->where(fn ($query) => $query->whereNull('whatsapp_instance_id')
                    ->orWhereHas('whatsappInstance', fn ($instance) => $instance->where('organization_id', $this->organizationId)))
                ->find($this->messageId);

            if (! $message || ($message->direction !== 'inbound'
                && ! ($message->direction === 'outbound' && data_get($message->payload, 'source') === 'whatsapp_external'))) {
                return;
            }
            if ($message->whatsappInstance && ! app(MessagingAccessPolicy::class)->allows($message->whatsappInstance)) {
                Log::notice('Inbound attachment capture blocked by messaging access policy.', [
                    'organization_id' => $this->organizationId,
                    'message_id' => $this->messageId,
                ]);

                return;
            }

            try {
                $attachment = $service->captureInboundAttachment($message);
                if ($attachment === null && $message->mediaCaptureStatus() === ConversationAttachmentService::CAPTURE_REJECTED) {
                    Log::notice('Inbound document rejected by attachment policy.', [
                        'organization_id' => $this->organizationId,
                        'message_id' => $this->messageId,
                    ]);

                    return;
                }
                Log::info('Inbound attachment captured.', [
                    'organization_id' => $this->organizationId,
                    'conversation_id' => $message->conversation_id,
                    'message_id' => $this->messageId,
                    'attachment_id' => $attachment?->id,
                ]);
            } catch (StorageQuotaExceededException) {
                Log::notice('Inbound attachment capture blocked by storage quota.', [
                    'organization_id' => $this->organizationId,
                    'message_id' => $this->messageId,
                ]);
            } catch (Throwable $exception) {
                Log::warning('Inbound attachment capture failed; job will retry.', [
                    'organization_id' => $this->organizationId,
                    'message_id' => $this->messageId,
                    'exception' => $exception::class,
                ]);
                throw $exception;
            }
        });
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Inbound attachment capture exhausted its retries.', [
            'organization_id' => $this->organizationId,
            'message_id' => $this->messageId,
            'exception' => $exception ? $exception::class : null,
        ]);
    }
}
