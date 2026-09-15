<?php

namespace App\Services\Realtime;

use App\Events\ConversationChanged;
use App\Models\Conversation;
use App\Models\ConversationChange;
use App\Models\ConversationMessage;
use Illuminate\Support\Facades\Log;

class ConversationChangeRecorder
{
    public function recordConversation(Conversation $conversation, string $change = 'conversation.updated'): ConversationChange
    {
        return $this->record(
            (int) $conversation->organization_id,
            (int) $conversation->id,
            null,
            $change,
        );
    }

    public function recordMessage(ConversationMessage $message, string $change): ConversationChange
    {
        $telemetry = (array) (($message->payload ?? [])['realtime'] ?? []);

        return $this->record(
            (int) $message->organization_id,
            (int) $message->conversation_id,
            (int) $message->id,
            $change,
            $telemetry,
        );
    }

    /** @param array<string, mixed> $telemetry */
    public function record(
        int $organizationId,
        ?int $conversationId,
        ?int $messageId,
        string $change,
        array $telemetry = [],
    ): ConversationChange {
        $correlationId = $this->correlationId($telemetry);
        $record = ConversationChange::query()->create([
            'organization_id' => $organizationId,
            'conversation_id' => $conversationId,
            'message_id' => $messageId,
            'change' => $change,
            'correlation_id' => $correlationId,
            'provider_received_at' => $telemetry['provider_received_at'] ?? null,
            'webhook_received_at' => $telemetry['webhook_received_at'] ?? null,
            'message_persisted_at' => $telemetry['message_persisted_at'] ?? null,
            'metadata' => ['recorded_at' => now()->toISOString()],
        ]);

        Log::channel('realtime')->info('Realtime change recorded.', [
            'stage' => 'event_created',
            'cursor' => $record->id,
            'organization_id' => $organizationId,
            'conversation_id' => $conversationId,
            'message_id' => $messageId,
            'change' => $change,
            'correlation_id' => $correlationId,
            'event_created_at' => $record->created_at?->toISOString(),
        ]);

        if (config('realtime.broadcast_enabled', false)) {
            ConversationChanged::dispatch(
                $organizationId,
                $conversationId ?? 0,
                $messageId,
                $change,
                (int) $record->id,
                $correlationId,
                array_filter([
                    'provider_received_at' => $record->provider_received_at?->toISOString(),
                    'webhook_received_at' => $record->webhook_received_at?->toISOString(),
                    'message_persisted_at' => $record->message_persisted_at?->toISOString(),
                    'event_created_at' => $record->created_at?->toISOString(),
                ]),
            );
        }

        return $record;
    }

    /** @param array<string, mixed> $telemetry */
    private function correlationId(array $telemetry): ?string
    {
        $correlationId = $telemetry['correlation_id'] ?? request()?->attributes->get('correlation_id');

        return is_string($correlationId) && $correlationId !== '' ? mb_substr($correlationId, 0, 128) : null;
    }
}
