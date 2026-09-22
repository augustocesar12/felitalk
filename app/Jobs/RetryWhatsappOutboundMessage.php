<?php

namespace App\Jobs;

use App\Models\ConversationMessage;
use App\Tenancy\TenantContext;
use App\Services\WhatsApp\OutboundMessageRetryService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RetryWhatsappOutboundMessage implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $messageId,
        public readonly int $organizationId,
    ) {}

    public function handle(OutboundMessageRetryService $retryService, TenantContext $tenantContext): void
    {
        $tenantContext->run($this->organizationId, function () use ($retryService): void {
            $message = ConversationMessage::query()
                ->where('organization_id', $this->organizationId)
                ->find($this->messageId);

            if ($message) {
                $retryService->processRetry($message);
            }
        });

    }
}
