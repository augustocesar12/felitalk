<?php

namespace App\Services\Messaging;

use App\Models\ConversationMessage;
use App\Services\WhatsApp\ConversationAttachmentService;
use App\Services\WhatsApp\EvolutionGoService;
use App\Services\WhatsApp\MessageService;
use App\Services\WhatsApp\WhatsAppCloudApiService;
use Illuminate\Support\Facades\DB;

class OutboundMessageSender
{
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
            app(MessageService::class)->markAsFailed($message, ['reason' => 'plan_denied']);

            return;
        }
        // A crash after transport must not cause a second send. Operator reconciles 'sending'.
        $claimed = ConversationMessage::whereKey($message->id)->where('status', 'pending')->whereNull('deleted_at')->update(['status' => 'sending']);
        if (! $claimed) {
            return;
        }
        $message->refresh();
        try {
            $provider = app($instance->isCloudApiProvider() ? WhatsAppCloudApiService::class : EvolutionGoService::class);
            $phone = (string) ($conversation->contact?->phone ?? $message->contact_phone);
            $response = $message->message_type === 'text'
                ? $provider->sendText($instance, $phone, (string) $message->body)
                : $provider->sendAttachment($instance, $phone, app(ConversationAttachmentService::class)->resolveAttachmentOrFail($message), $message->body);
        } catch (\Throwable $e) {
            // Unknown delivery outcome: explicit reconciliation, never automatic retransmission.
            $message->update(['payload' => array_merge($message->payload ?? [], ['delivery_uncertain' => true])]);
            throw $e;
        }
        DB::transaction(function () use ($message, $response, $conversation) {
            $service = app(MessageService::class);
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
