<?php

namespace App\Jobs;

use App\Models\WhatsappInstance;
use App\Services\Messaging\MessagingAccessPolicy;
use App\Services\WhatsApp\ExternalWhatsAppMessageService;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class SyncEvolutionExternalMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    public function __construct(
        public int $organizationId,
        public int $instanceId,
        public array $messageData,
    ) {}

    public function handle(TenantContext $tenants, ExternalWhatsAppMessageService $messages, MessagingAccessPolicy $access): void
    {
        $tenants->run($this->organizationId, function () use ($messages, $access) {
            $instance = WhatsappInstance::where('organization_id', $this->organizationId)
                ->where('is_active', true)->find($this->instanceId);
            if (! $instance || ! $access->allows($instance) || $instance->provider !== 'evolution_go') {
                return;
            }

            if (! $messages->sync($instance, $this->messageData)) {
                if ($this->attempts() < $this->tries) {
                    $this->release(15);
                } else {
                    Log::warning('Ambiguous Evolution outbound echo requires reconciliation.', [
                        'organization_id' => $this->organizationId,
                        'instance_id' => $this->instanceId,
                        'external_message_id' => $this->messageData['external_message_id'] ?? null,
                    ]);
                }
            }
        });
    }
}
