<?php

namespace App\Services\Messaging;

use App\Models\ConversationMessage;
use App\Models\DomainEvent;
use App\Services\Scheduling\GuidedAudioInput;

final class EventEnvelopeFactory
{
    public function make(DomainEvent $event): array
    {
        $message = ConversationMessage::query()->where('organization_id', $event->organization_id)->find($event->payload['message_id'] ?? 0);
        $data = $message ? $message->only(['id', 'body', 'message_type', 'direction', 'status', 'contact_phone'])
            : collect($event->payload)->except(['message_data', 'provider_payload', 'credentials'])->all();
        if ($event->type === GuidedAudioInput::EVENT) {
            $data['body'] = $message && (int) $message->conversation_id === (int) $event->conversation_id
                ? app(GuidedAudioInput::class)->forAutomation($message) : null;
            $data['semantic_source'] = 'audio_transcription';
            $data['message_occurred_at'] = $message?->created_at?->toISOString();
        }
        if ($event->conversation_id !== null) {
            $data['conversation_id'] = $event->conversation_id;
        }

        return [
            'id' => $event->event_id, 'event' => $event->type, 'version' => EventCatalog::VERSION,
            'occurred_at' => $event->created_at->toISOString(), 'tenant_id' => (string) $event->organization_id,
            'correlation_id' => $event->payload['correlation_id'] ?? null, 'data' => $data,
        ];
    }
}
