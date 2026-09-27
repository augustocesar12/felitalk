<?php

namespace App\Console\Commands;

use App\Jobs\DeleteAttachmentObject;
use App\Models\AttachmentDeletionOutbox;
use Illuminate\Console\Command;

class RetryAttachmentDeletionsCommand extends Command
{
    protected $signature = 'attachments:retry-deletions {--limit=100}';

    protected $description = 'Retry pending or failed attachment object deletions.';

    public function handle(): int
    {
        $limit = max(1, min(1000, (int) $this->option('limit')));
        $records = AttachmentDeletionOutbox::query()
            ->whereIn('status', [
                AttachmentDeletionOutbox::STATUS_PENDING,
                AttachmentDeletionOutbox::STATUS_FAILED,
                AttachmentDeletionOutbox::STATUS_PROCESSING,
            ])
            ->where(fn ($query) => $query->whereNull('available_at')->orWhere('available_at', '<=', now()))
            ->orderBy('id')
            ->limit($limit)
            ->get(['id']);

        foreach ($records as $record) {
            DeleteAttachmentObject::dispatch((int) $record->id);
        }

        $this->info('Exclusões de anexos enfileiradas: '.$records->count());

        return self::SUCCESS;
    }
}
