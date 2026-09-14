<?php

namespace App\Services\Messaging;

use App\Jobs\ProcessDomainEvent;
use App\Models\Conversation;
use App\Models\DomainEvent;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class DomainEventBus
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public function record(int $organizationId, ?int $conversationId, string $type, array $payload, string $key): DomainEvent
    {
        if ($this->tenantContext->hasTenant()) {
            $this->tenantContext->assertOrganization($organizationId);
        }

        $payload = array_merge([
            'correlation_id' => request()?->attributes->get('correlation_id'),
            'event_recorded_at' => now()->toISOString(),
        ], $payload);

        return $this->tenantContext->run($organizationId, function () use ($organizationId, $conversationId, $type, $payload, $key): DomainEvent {
            if ($conversationId !== null && ! Conversation::query()
                ->where('organization_id', $this->tenantContext->id())
                ->whereKey($conversationId)
                ->exists()) {
                throw new LogicException('The conversation does not belong to the active tenant.');
            }

            $event = DomainEvent::firstOrCreate(['deduplication_key' => $organizationId.':'.$key], [
                'event_id' => (string) Str::uuid(), 'organization_id' => $organizationId,
                'conversation_id' => $conversationId, 'type' => $type, 'payload' => $payload,
            ]);
            // The durable record is the source of truth; a scheduler recovers missed dispatches.
            DB::afterCommit(function () use ($event) {
                try {
                    if (config('event_engine.enabled')) {
                        ProcessDomainEvent::dispatch($event->id, (int) $event->organization_id);
                    } else {
                        // Local/test use the same logical handler without requiring a broker.
                        ProcessDomainEvent::dispatchSync($event->id, (int) $event->organization_id);
                    }
                } catch (\Throwable) {
                    report(new \RuntimeException('Event persisted; queue unavailable. Event '.$event->event_id));
                }
            });

            return $event;
        });
    }
}
