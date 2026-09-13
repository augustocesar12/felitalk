<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ConversationChanged implements ShouldBroadcast, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly int $organizationId,
        public readonly int $conversationId,
        public readonly ?int $messageId = null,
        public readonly string $change = 'updated',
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
        return [
            'conversation_id' => $this->conversationId,
            'message_id' => $this->messageId,
            'change' => $this->change,
            'occurred_at' => now()->toISOString(),
        ];
    }
}
