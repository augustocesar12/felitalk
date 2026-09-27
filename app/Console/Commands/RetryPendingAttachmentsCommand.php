<?php

namespace App\Console\Commands;

use App\Jobs\CaptureInboundConversationAttachment;
use App\Jobs\RetryGeneratedConversationAttachment;
use App\Models\ConversationMessage;
use App\Services\WhatsApp\ConversationAttachmentService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class RetryPendingAttachmentsCommand extends Command
{
    protected $signature = 'attachments:retry-pending
        {--organization_id= : Restrict retries to one organization}
        {--limit=100 : Maximum messages to queue}
        {--type=all : all, inbound or generated}';

    protected $description = 'Queue controlled retries for quota-blocked inbound and generated attachments.';

    public function handle(): int
    {
        $organizationId = $this->option('organization_id');
        if ($organizationId !== null && (! ctype_digit((string) $organizationId) || (int) $organizationId < 1)) {
            throw new InvalidArgumentException('The --organization_id option must be a positive organization ID.');
        }

        $type = (string) $this->option('type');
        if (! in_array($type, ['all', 'inbound', 'generated'], true)) {
            throw new InvalidArgumentException('The --type option must be all, inbound or generated.');
        }

        $limit = max(1, min(1000, (int) $this->option('limit')));
        $messages = ConversationMessage::query()
            ->when($organizationId !== null, fn ($query) => $query->where('organization_id', (int) $organizationId))
            ->where(function ($query) use ($type): void {
                if ($type !== 'generated') {
                    $query->orWhere(function ($inbound): void {
                        $inbound->where('direction', 'inbound')
                            ->where('payload->media_capture->status', ConversationAttachmentService::CAPTURE_QUOTA_BLOCKED);
                    });
                }
                if ($type !== 'inbound') {
                    $query->orWhere(function ($generated): void {
                        $generated->where('direction', 'outbound')
                            ->whereIn('payload->internal_media->status', ['quota_blocked', 'storage_failed', 'provider_failed']);
                    });
                }
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($messages as $message) {
            if ($message->direction === 'inbound') {
                CaptureInboundConversationAttachment::dispatch((int) $message->id, (int) $message->organization_id);
            } else {
                RetryGeneratedConversationAttachment::dispatch((int) $message->id, (int) $message->organization_id);
            }
        }

        $this->info('Retries de anexos enfileirados: '.$messages->count());

        return self::SUCCESS;
    }
}
