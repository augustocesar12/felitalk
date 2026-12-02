<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Messaging\DomainEventBus;
use App\Services\Messaging\GovernorStatus;
use App\Services\Messaging\OutboundMessagePriority;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class MessageService
{
    public function isDuplicate(int $organizationId, ?string $externalMessageId, ?int $whatsappInstanceId = null): bool
    {
        if (! $externalMessageId) {
            return false;
        }

        return ConversationMessage::query()
            ->where('organization_id', $organizationId)
            ->where('external_message_id', $externalMessageId)
            ->when(
                $whatsappInstanceId !== null,
                fn ($query) => $query->where('whatsapp_instance_id', $whatsappInstanceId)
            )
            ->exists();
    }

    public function createInboundMessage(Conversation $conversation, array $messageData): ConversationMessage
    {
        $payload = $messageData['payload'];
        $replyTo = $this->resolveInboundReplyTarget($conversation, $messageData);
        $replyContext = $this->replyContext(
            $replyTo,
            $messageData['reply_to_external_message_id'] ?? null,
            $messageData['reply_to_participant'] ?? null,
            $messageData['reply_to_body'] ?? null,
        );
        if ($replyContext !== null) {
            $payload['reply_context'] = $replyContext;
        }
        if (filled($messageData['provider_jid'] ?? null)) {
            $payload['provider_jid'] = $messageData['provider_jid'];
        }
        if (filled($messageData['interactive_reply_id'] ?? null)) {
            $payload['interactive_reply'] = [
                'id' => (string) $messageData['interactive_reply_id'],
                'title' => (string) ($messageData['interactive_reply_title'] ?? $messageData['body'] ?? ''),
            ];
        }
        $payload['realtime'] = array_filter([
            'correlation_id' => request()?->attributes->get('correlation_id'),
            'provider_received_at' => filled($messageData['received_at'] ?? null)
                ? Carbon::parse($messageData['received_at'])->toISOString()
                : null,
            'webhook_received_at' => now()->toISOString(),
        ]);

        if (! empty($messageData['shared_contacts']) && is_array($messageData['shared_contacts'])) {
            $payload['parsed_shared_contacts'] = $messageData['shared_contacts'];
        }

        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'external_message_id' => $messageData['external_message_id'],
            'reply_to_message_id' => $replyTo?->id,
            'reply_to_external_message_id' => $messageData['reply_to_external_message_id'] ?? null,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $messageData['phone'],
            'message_type' => $messageData['message_type'],
            'body' => $messageData['body'],
            'media_url' => $messageData['media_url'],
            'media_mime_type' => $messageData['media_mime_type'],
            'status' => 'received',
            'payload' => $payload,
            'received_at' => $messageData['received_at'],
        ]);

        $payload = $message->payload ?? [];
        $payload['realtime']['message_persisted_at'] = $message->created_at?->toISOString();
        $message->forceFill(['payload' => $payload])->saveQuietly();

        return $message;
    }

    public function createOutboundMessage(
        Conversation $conversation,
        ?User $user,
        string $body,
        ?ConversationMessage $replyTo = null
    ): ConversationMessage {
        $replyContext = $this->validatedOutboundReplyContext($conversation, $replyTo);

        return ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'reply_to_message_id' => $replyTo?->id,
            'reply_to_external_message_id' => $replyTo?->external_message_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'outbound_source' => OutboundMessageSource::Human->value,
            'outbound_purpose' => OutboundMessagePurpose::Conversation->value,
            'outbound_priority' => OutboundMessagePriority::Normal->value,
            'sender_user_id' => $user?->id,
            'contact_phone' => $conversation->contact?->phone,
            'message_type' => 'text',
            'body' => $body,
            'status' => 'pending',
            'governor_status' => GovernorStatus::Pending->value,
            'payload' => [
                'source' => 'panel',
                'reply_context' => $replyContext,
            ],
            'sent_at' => now(),
        ]);
    }

    public function createOutboundMediaMessage(
        Conversation $conversation,
        ?User $user,
        ?string $body,
        string $messageType,
        string $mimeType,
        ?ConversationMessage $replyTo = null
    ): ConversationMessage {
        $replyContext = $this->validatedOutboundReplyContext($conversation, $replyTo);

        return ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'reply_to_message_id' => $replyTo?->id,
            'reply_to_external_message_id' => $replyTo?->external_message_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'outbound_source' => OutboundMessageSource::Human->value,
            'outbound_purpose' => OutboundMessagePurpose::Conversation->value,
            'outbound_priority' => OutboundMessagePriority::Normal->value,
            'sender_user_id' => $user?->id,
            'contact_phone' => $conversation->contact?->phone,
            'message_type' => $messageType,
            'body' => $body,
            'media_mime_type' => $mimeType,
            'status' => 'pending',
            'governor_status' => GovernorStatus::Pending->value,
            'payload' => [
                'source' => 'panel',
                'reply_context' => $replyContext,
            ],
            'sent_at' => now(),
        ]);
    }

    public function createSystemOutboundMessage(
        Conversation $conversation,
        string $body,
        array $payload = [],
        OutboundMessageSource $source = OutboundMessageSource::System,
        OutboundMessagePurpose $purpose = OutboundMessagePurpose::Notification,
        OutboundMessagePriority $priority = OutboundMessagePriority::Normal,
    ): ConversationMessage {
        return ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'outbound_source' => $source->value,
            'outbound_purpose' => $purpose->value,
            'outbound_priority' => $priority->value,
            'contact_phone' => $conversation->contact?->phone,
            'message_type' => 'text',
            'body' => $body,
            'status' => 'pending',
            'governor_status' => GovernorStatus::Pending->value,
            'payload' => array_merge([
                'source' => 'auto_reply',
                'preserve_conversation_last_message' => true,
            ], $payload),
            'sent_at' => now(),
        ]);
    }

    public function createSystemOutboundMediaMessage(
        Conversation $conversation,
        ?string $body,
        string $messageType,
        string $mimeType,
        array $payload = [],
        OutboundMessageSource $source = OutboundMessageSource::System,
        OutboundMessagePurpose $purpose = OutboundMessagePurpose::Notification,
        OutboundMessagePriority $priority = OutboundMessagePriority::Normal,
    ): ConversationMessage {
        return ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'outbound_source' => $source->value,
            'outbound_purpose' => $purpose->value,
            'outbound_priority' => $priority->value,
            'contact_phone' => $conversation->contact?->phone,
            'message_type' => $messageType,
            'body' => $body,
            'media_mime_type' => $mimeType,
            'status' => 'pending',
            'governor_status' => GovernorStatus::Pending->value,
            'payload' => array_merge([
                'source' => 'system_media',
                'preserve_conversation_last_message' => true,
            ], $payload),
            'sent_at' => now(),
        ]);
    }

    public function markAsSent(ConversationMessage $message, array $response): void
    {
        $message->refresh();
        $message->forceFill([
            'status' => $message->status === 'read' ? 'read' : 'sent',
            'external_message_id' => $response['external_message_id'] ?? $message->external_message_id,
            'payload' => array_merge($message->payload ?? [], [
                'send_mode' => 'real',
                'send_response' => $this->sanitizeSendPayload($response),
                'delivery_uncertain' => false,
                'requires_reconciliation' => false,
            ]),
        ])->save();
    }

    public function markAsFailed(ConversationMessage $message, array $response): void
    {
        if (($response['reason'] ?? null) === 'canonical_outbound_pipeline_failed') {
            $message->refresh();
            // Legacy synchronous producers catch pipeline exceptions. Preserve
            // the durable Governor/reconciliation outcome instead of replacing
            // it with a generic failure that loses its recovery semantics.
            if ($message->governor_status === 'evaluation_failed'
                || data_get($message->payload, 'delivery_uncertain', false)
                || data_get($message->payload, 'requires_reconciliation', false)) {
                return;
            }
        }

        $message->forceFill([
            'status' => 'failed',
            'payload' => array_merge($message->payload ?? [], [
                'send_mode' => 'real',
                'send_error' => $this->sanitizeSendPayload($response),
            ]),
        ])->save();
    }

    public function markAsPendingRetry(ConversationMessage $message): void
    {
        $payload = $message->payload ?? [];

        $message->forceFill([
            'status' => 'pending',
            'payload' => array_merge($payload, [
                'retry_count' => (int) ($payload['retry_count'] ?? 0) + 1,
                'last_retry_at' => now()->toISOString(),
            ]),
            'sent_at' => now(),
        ])->save();
    }

    public function markAsSentSimulated(ConversationMessage $message): void
    {
        $message->forceFill([
            'status' => 'sent_simulated',
            'payload' => array_merge($message->payload ?? [], [
                'simulated' => true,
                'send_mode' => 'simulated',
                'simulated_at' => now()->toISOString(),
            ]),
        ])->save();
    }

    public function syncOutboundStatusFromWebhook(WhatsappInstance $instance, array $payload, string $phone): ?ConversationMessage
    {
        $data = $payload['data'] ?? $payload;
        $key = $data['key'] ?? [];
        $externalMessageId = $key['id'] ?? $data['keyId'] ?? null;
        $providerMessageId = $data['messageId'] ?? $data['message_id'] ?? null;
        $status = $this->normalizeWebhookStatus($data['status'] ?? $data['update']['status'] ?? null);

        $message = $this->findOutboundMessageForStatusUpdate(
            $instance,
            $phone,
            is_string($externalMessageId) ? $externalMessageId : null,
            is_string($providerMessageId) ? $providerMessageId : null
        );

        if (! $message) {
            return null;
        }

        $attributes = [
            'payload' => array_merge($message->payload ?? [], [
                'send_update' => [
                    'provider_status' => $status,
                    'provider_message_id' => $providerMessageId,
                    'external_message_id' => $externalMessageId,
                    'received_at' => now()->toISOString(),
                ],
            ]),
        ];

        if (filled($externalMessageId) && blank($message->external_message_id)) {
            $attributes['external_message_id'] = $externalMessageId;
        }

        if ($status === 'READ') {
            $attributes['status'] = 'read';
            $attributes['delivered_at'] = $message->delivered_at ?? now();
            $attributes['read_at'] = now();
        } elseif ($status === 'DELIVERY_ACK') {
            $attributes['status'] = 'sent';
            $attributes['delivered_at'] = $message->delivered_at ?? now();
        } elseif ($status !== null) {
            $attributes['status'] = 'sent';
        }

        if ($message->status === 'read' && ($attributes['status'] ?? null) === 'sent') {
            $attributes['status'] = 'read';
        }
        if ($status !== null) {
            unset($attributes['payload']['delivery_uncertain']);
            unset($attributes['payload']['requires_reconciliation']);
        }
        DB::transaction(function () use ($message, $attributes, $status) {
            $message->forceFill($attributes)->save();
            if ($status !== null) {
                app(DomainEventBus::class)->record($message->organization_id, $message->conversation_id,
                    'message.status_changed', ['message_id' => $message->id, 'status' => $message->status], 'status:'.$message->id.':'.$status);
            }
        });

        return $message->refresh();
    }

    /** @param array<string, mixed> $messageData */
    private function resolveInboundReplyTarget(Conversation $conversation, array $messageData): ?ConversationMessage
    {
        $externalId = trim((string) ($messageData['reply_to_external_message_id'] ?? ''));
        if ($externalId === '') {
            return null;
        }

        return ConversationMessage::query()
            ->where('organization_id', $conversation->organization_id)
            ->where('whatsapp_instance_id', $conversation->whatsapp_instance_id)
            ->where('external_message_id', $externalId)
            ->first();
    }

    /** @return array<string, mixed>|null */
    private function validatedOutboundReplyContext(
        Conversation $conversation,
        ?ConversationMessage $replyTo
    ): ?array {
        if (! $replyTo) {
            return null;
        }

        $replyTo->loadMissing(['conversation.contact', 'senderUser', 'attachments']);
        $sameTenant = (int) $replyTo->organization_id === (int) $conversation->organization_id;
        $sameChannel = $conversation->isInternalPortal()
            ? (int) $replyTo->conversation_id === (int) $conversation->id
            : (int) $replyTo->whatsapp_instance_id === (int) $conversation->whatsapp_instance_id
                && $replyTo->conversation
                && $replyTo->conversation->sharesChannelWith($conversation);

        if (! $sameTenant || ! $sameChannel) {
            throw new InvalidArgumentException('A mensagem citada não pertence a este atendimento.');
        }
        if (! $conversation->isInternalPortal() && blank($replyTo->external_message_id)) {
            throw new InvalidArgumentException('A mensagem citada ainda não possui confirmação do WhatsApp.');
        }

        return $this->replyContext(
            $replyTo,
            $replyTo->external_message_id,
            data_get($replyTo->payload, 'provider_jid')
        );
    }

    /** @return array<string, mixed>|null */
    private function replyContext(
        ?ConversationMessage $replyTo,
        ?string $externalId,
        ?string $participant = null,
        ?string $fallbackBody = null,
    ): ?array {
        if (! $replyTo && blank($externalId) && blank($fallbackBody)) {
            return null;
        }

        $label = $replyTo
            ? ($replyTo->direction === 'inbound'
                ? ($replyTo->conversation?->contact?->name ?: 'Cliente')
                : ($replyTo->senderUser?->name ?: 'Atendente'))
            : 'Mensagem citada';

        return array_filter([
            'message_id' => $replyTo?->id,
            'external_message_id' => $externalId,
            'participant' => $participant,
            'label' => $label,
            'body' => Str::limit($replyTo?->displayBody() ?: (string) $fallbackBody, 500),
            'message_type' => $replyTo?->message_type,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    private function sanitizeSendPayload(array $payload): array
    {
        unset($payload['api_key'], $payload['apikey'], $payload['authorization'], $payload['Authorization']);

        return $payload;
    }

    private function normalizeWebhookStatus(mixed $status): ?string
    {
        if (is_string($status) && $status !== '') {
            return strtoupper($status);
        }

        return match ((int) $status) {
            1 => 'SERVER_ACK',
            2 => 'DEVICE_ACK',
            3 => 'DELIVERY_ACK',
            4 => 'READ',
            5 => 'PLAYED',
            default => null,
        };
    }

    private function findOutboundMessageForStatusUpdate(
        WhatsappInstance $instance,
        string $phone,
        ?string $externalMessageId,
        ?string $providerMessageId
    ): ?ConversationMessage {
        if ($externalMessageId) {
            $exactMatch = ConversationMessage::query()
                ->where('organization_id', $instance->organization_id)
                ->where('whatsapp_instance_id', $instance->id)
                ->where('direction', 'outbound')
                ->where('external_message_id', $externalMessageId)
                ->latest('id')
                ->first();

            if ($exactMatch) {
                return $exactMatch;
            }
        }

        $recentMessages = ConversationMessage::query()
            ->where('organization_id', $instance->organization_id)
            ->where('whatsapp_instance_id', $instance->id)
            ->where('direction', 'outbound')
            ->where('contact_phone', $phone)
            ->where('created_at', '>=', Carbon::now()->subHours(6))
            ->latest('id')
            ->limit(10)
            ->get();

        if ($providerMessageId) {
            $providerMatch = $recentMessages->first(function (ConversationMessage $message) use ($providerMessageId) {
                $sendResponse = $message->payload['send_response'] ?? [];
                $sendUpdate = $message->payload['send_update'] ?? [];

                return ($sendResponse['body']['data']['messageId'] ?? null) === $providerMessageId
                    || ($sendResponse['body']['messageId'] ?? null) === $providerMessageId
                    || ($sendUpdate['provider_message_id'] ?? null) === $providerMessageId;
            });

            if ($providerMatch) {
                return $providerMatch;
            }
        }

        return $recentMessages
            ->first(fn (ConversationMessage $message) => in_array($message->status, ['pending', 'failed', 'sent'], true))
            ?? $recentMessages->first();
    }
}
