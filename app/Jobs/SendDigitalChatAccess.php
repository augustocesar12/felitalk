<?php

namespace App\Jobs;

use App\Models\ConversationMessage;
use App\Services\Messaging\OutboundIntentService;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class SendDigitalChatAccess implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $organizationId, public int $messageId) {}

    public function handle(TenantContext $tenants, OutboundIntentService $outbound): void
    {
        Cache::lock('digital-chat-message:'.$this->messageId, 90)->block(5, function () use ($tenants, $outbound) {
            $tenants->run($this->organizationId, function () use ($outbound) {
                $message = ConversationMessage::where('organization_id', $this->organizationId)->findOrFail($this->messageId);
                if ($message->status === 'pending') {
                    $outbound->request($message);
                }
            });
        });
    }
}
