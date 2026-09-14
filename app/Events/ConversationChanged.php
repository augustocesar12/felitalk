<?php

namespace App\Events;

use App\Models\ConversationChange;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class ConversationChanged implements ShouldBroadcast, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly int $organizationId,
        public readonly int $conversationId,
        public readonly ?int $messageId = null,
        public readonly string $change = 'updated',
        public readonly ?int $cursor = null,
        public readonly ?string $correlationId = null,
        public readonly array $telemetry = [],
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("organizations.{$this->organizationId}.conversations"),
            new PrivateChannel("organizations.{$this->organizationId}.conversations.{$this->conversationId}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'conversation.changed';
    }

    public function broadcastQueue(): string
    {
        return 'realtime';
    }

    public function broadcastWith(): array
    {
        $broadcastDispatchedAt = now();
        $eventCreatedAt = isset($this->telemetry['event_created_at'])
            ? Carbon::parse($this->telemetry['event_created_at'])
            : null;

        Log::channel('realtime')->info('Realtime broadcast dispatched.', [
            'stage' => 'broadcast_dispatched',
            'cursor' => $this->cursor,
            'organization_id' => $this->organizationId,
            'conversation_id' => $this->conversationId,
            'message_id' => $this->messageId,
            'change' => $this->change,
            'correlation_id' => $this->correlationId,
            'broadcast_dispatched_at' => $broadcastDispatchedAt->toISOString(),
            'queue_lag_ms' => $eventCreatedAt?->diffInMilliseconds($broadcastDispatchedAt),
        ]);
        if ($this->cursor) {
            ConversationChange::query()->whereKey($this->cursor)->update([
                'broadcast_dispatched_at' => $broadcastDispatchedAt,
            ]);
        }

        return [
            'conversation_id' => $this->conversationId,
            'message_id' => $this->messageId,
            'change' => $this->change,
            'cursor' => $this->cursor,
            'correlation_id' => $this->correlationId,
            ...$this->telemetry,
            'broadcast_dispatched_at' => $broadcastDispatchedAt->toISOString(),
            'occurred_at' => $broadcastDispatchedAt->toISOString(),
        ];
    }
}
