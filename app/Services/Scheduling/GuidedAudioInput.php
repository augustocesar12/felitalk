<?php

namespace App\Services\Scheduling;

use App\Models\AutomationWebhook;
use App\Models\ConversationAttachmentTranscription;
use App\Models\ConversationMessage;
use App\Services\Messaging\DomainEventBus;

final class GuidedAudioInput
{
    public const EVENT = 'message.transcribed';

    public function text(ConversationMessage $message): ?string
    {
        if ($message->direction !== 'inbound' || $message->deleted_at !== null) {
            return null;
        }
        if ($message->message_type === 'text') {
            return (string) $message->body;
        }
        if ($message->message_type !== 'audio' || $message->sender_type !== 'contact'
            || ! $message->organization?->hasFeature('audio_transcription')) {
            return null;
        }

        $transcripts = ConversationAttachmentTranscription::query()
            ->where('organization_id', $message->organization_id)
            ->where('conversation_id', $message->conversation_id)
            ->where('conversation_message_id', $message->id)
            ->where('status', ConversationAttachmentTranscription::STATUS_COMPLETED)
            ->whereHas('attachment', fn ($query) => $query
                ->where('organization_id', $message->organization_id)
                ->where('conversation_id', $message->conversation_id)
                ->where('conversation_message_id', $message->id)
                ->where('direction', 'inbound')
                ->where('media_type', 'audio'))
            ->limit(2)->pluck('transcript');
        if ($transcripts->count() !== 1) {
            return null;
        }
        $text = trim((string) $transcripts->first());

        return $text !== '' && mb_strlen($text) <= 4000 ? $text : null;
    }

    public function isCurrent(ConversationMessage $message): bool
    {
        return $message->created_at !== null
            && $message->created_at->gte(now()->subMinutes(30))
            && ! ConversationMessage::query()
                ->where('organization_id', $message->organization_id)
                ->where('conversation_id', $message->conversation_id)
                ->where('direction', 'inbound')
                ->where('id', '>', $message->id)->exists();
    }

    public function forAutomation(ConversationMessage $message): ?string
    {
        $conversation = $message->conversation;
        if ($message->message_type !== 'audio' || ! $conversation
            || (int) $conversation->organization_id !== (int) $message->organization_id
            || $conversation->contact_id === null || $conversation->origin === 'internal_portal'
            || $conversation->status === 'closed'
            || ! $this->isCurrent($message)
            || app(ServicesAutomationPolicy::class)->engine($conversation) !== ServicesAutomationPolicy::ENGINE_TRADITIONAL
            || app(ServicesAutomationPolicy::class)->blockReason($conversation) !== null) {
            return null;
        }

        return $this->text($message);
    }

    public function publish(ConversationAttachmentTranscription $transcription): void
    {
        if ($transcription->status !== ConversationAttachmentTranscription::STATUS_COMPLETED) {
            return;
        }
        $message = ConversationMessage::query()
            ->where('organization_id', $transcription->organization_id)
            ->where('conversation_id', $transcription->conversation_id)
            ->find($transcription->conversation_message_id);
        if (! $message || ! AutomationWebhook::query()
            ->eligibleForDomainEvent((int) $message->organization_id, self::EVENT)->exists()
            || $this->forAutomation($message) === null) {
            return;
        }

        app(DomainEventBus::class)->record((int) $message->organization_id, (int) $message->conversation_id,
            self::EVENT, ['message_id' => $message->id], 'guided-audio:'.$message->id);
    }
}
