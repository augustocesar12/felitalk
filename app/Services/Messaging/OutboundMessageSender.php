<?php

namespace App\Services\Messaging;

use App\Models\ConversationMessage;
use App\Services\WhatsApp\ConversationAttachmentService;
use App\Services\WhatsApp\MessageService;
use Illuminate\Support\Facades\DB;

class OutboundMessageSender
{
    public function __construct(
        private readonly MessagingProviderRegistry $providers,
        private readonly ConversationAttachmentService $attachments,
        private readonly MessageService $messages,
    ) {}

    public function send(ConversationMessage $message): void
    {
        $message->refresh();
        if ($message->status !== 'pending' || $message->deleted_at) {
            return;
        }
        $message->loadMissing('conversation.contact', 'conversation.whatsappInstance');
        $conversation = $message->conversation;
        $instance = $conversation->whatsappInstance;
        if (! $instance?->is_active) {
            throw new \RuntimeException('Inactive WhatsApp instance.');
        }
        if (! $conversation->organization->hasFeature('conversations')) {
            $this->messages->markAsFailed($message, ['reason' => 'plan_denied']);

            return;
        }
        // A crash after transport must not cause a second send. Operator reconciles 'sending'.
        $claimed = ConversationMessage::whereKey($message->id)->where('status', 'pending')->whereNull('deleted_at')->update(['status' => 'sending']);
        if (! $claimed) {
            return;
        }
        $message->refresh();
        try {
            $phone = (string) ($conversation->contact?->phone ?? $message->contact_phone);
            $media = $message->message_type === 'text'
                ? null
                : MediaReference::fromAttachment($this->attachments->resolveAttachmentOrFail($message));
            $outbound = OutboundMessageDTO::fromMessage($message, $instance, $phone, $media);
            $response = $this->providers->forInstance($instance)->send($outbound)->toArray();
        } catch (\Throwable $e) {
            // Unknown delivery outcome: explicit reconciliation, never automatic retransmission.
            $message->update(['payload' => array_merge($message->payload ?? [], ['delivery_uncertain' => true])]);
            throw $e;
        }
        DB::transaction(function () use ($message, $response, $conversation) {
            $service = $this->messages;
            if ($response['ok'] ?? false) {
                $service->markAsSent($message, $response);
                $message->update(['sent_at' => now()]);
                $conversation->update(['last_message' => mb_substr((string) $message->body, 0, 255), 'last_message_at' => now()]);
            } else {
                $service->markAsFailed($message, ['status' => $response['status'] ?? null, 'reason' => 'provider_rejected']);
            }
            $type = ($response['ok'] ?? false) ? 'message.sent' : 'message.failed';
            app(DomainEventBus::class)->record($message->organization_id, $conversation->id, $type,
                ['message_id' => $message->id, 'status' => $message->status], $type.':'.$message->id.':'.($message->payload['retry_count'] ?? 0));
        });
    }
}
