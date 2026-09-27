<?php

namespace App\Jobs;

use App\Models\ConversationMessage;
use App\Services\Payments\PaymentFlowService;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RetryGeneratedConversationAttachment implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 180;

    public array $backoff = [60, 300, 900];

    public function __construct(public readonly int $messageId, public readonly int $organizationId)
    {
        $this->onQueue('default');
    }

    public function handle(PaymentFlowService $service, TenantContext $tenants): void
    {
        $tenants->run($this->organizationId, function () use ($service): void {
            $message = ConversationMessage::query()
                ->where('organization_id', $this->organizationId)
                ->where('direction', 'outbound')
                ->find($this->messageId);

            if ($message) {
                $service->retryGeneratedAttachment($message);
            }
        });
    }
}
