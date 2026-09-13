<?php

namespace App\Services\Messaging;

use App\Jobs\ProcessDomainEvent;
use App\Models\DomainEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DomainEventBus
{
    public function record(int $organizationId, ?int $conversationId, string $type, array $payload, string $key): DomainEvent
    {
        $event = DomainEvent::firstOrCreate(['deduplication_key' => $organizationId.':'.$key], [
            'event_id' => (string) Str::uuid(), 'organization_id' => $organizationId,
            'conversation_id' => $conversationId, 'type' => $type, 'payload' => $payload,
        ]);
        // The durable record is the source of truth; a scheduler recovers missed dispatches.
        DB::afterCommit(function () use ($event) {
            try {
                ProcessDomainEvent::dispatch($event->id);
            } catch (\Throwable) {
                report(new \RuntimeException('Event persisted; queue unavailable. Event '.$event->event_id));
            }
        });

        return $event;
    }
}
