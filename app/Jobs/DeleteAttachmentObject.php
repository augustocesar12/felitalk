<?php

namespace App\Jobs;

use App\Services\Storage\AttachmentDeletionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DeleteAttachmentObject implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 180;

    public array $backoff = [30, 120, 300, 900];

    public function __construct(public readonly int $outboxId)
    {
        $this->onQueue('default');
    }

    public function handle(AttachmentDeletionService $service): void
    {
        $service->process($this->outboxId);
    }
}
