<?php

namespace App\Services\Messaging;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\DomainEvent;
use App\Models\User;
use App\Services\WhatsApp\MessageService;
use App\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class OutboundIntentService
{
    public function __construct(
        private MessageService $messages,
        private DomainEventBus $events,
        private OutboundDispatchService $dispatch,
        private TenantContext $tenants,
    ) {}

    public function createHumanText(
        Conversation $conversation,
        ?User $user,
        string $body,
        ?ConversationMessage $replyTo = null,
        ?string $idempotencyKey = null,
    ): ConversationMessage {
        return $this->createOnce(
            $conversation,
            $idempotencyKey,
            fn () => $this->messages->createOutboundMessage($conversation, $user, $body, $replyTo),
        );
    }

    public function createHumanMedia(
        Conversation $conversation,
        ?User $user,
        ?string $body,
        string $messageType,
        string $mimeType,
        ?ConversationMessage $replyTo = null,
        ?string $idempotencyKey = null,
    ): ConversationMessage {
        return $this->createOnce(
            $conversation,
            $idempotencyKey,
            fn () => $this->messages->createOutboundMediaMessage(
                $conversation,
                $user,
                $body,
                $messageType,
                $mimeType,
                $replyTo,
            ),
        );
    }

    public function createSystemText(
        Conversation $conversation,
        string $body,
        OutboundMessageSource $source,
        OutboundMessagePurpose $purpose,
        array $payload = [],
        OutboundMessagePriority $priority = OutboundMessagePriority::Normal,
        ?string $idempotencyKey = null,
    ): ConversationMessage {
        unset($payload['contextual_identity']);
        $identity = app(ContextualMessageIdentity::class)->capture($conversation, $source, $payload, $body);
        if ($identity !== null) {
            $payload['contextual_identity'] = $identity;
        }

        return $this->createOnce(
            $conversation,
            $idempotencyKey,
            fn () => $this->messages->createSystemOutboundMessage(
                $conversation,
                $body,
                $payload,
                $source,
                $purpose,
                $priority,
            ),
        );
    }

    public function createSystemMedia(
        Conversation $conversation,
        ?string $body,
        string $messageType,
        string $mimeType,
        OutboundMessageSource $source,
        OutboundMessagePurpose $purpose,
        array $payload = [],
        OutboundMessagePriority $priority = OutboundMessagePriority::Normal,
        ?string $idempotencyKey = null,
    ): ConversationMessage {
        return $this->createOnce(
            $conversation,
            $idempotencyKey,
            fn () => $this->messages->createSystemOutboundMediaMessage(
                $conversation,
                $body,
                $messageType,
                $mimeType,
                $payload,
                $source,
                $purpose,
                $priority,
            ),
        );
    }

    /**
     * The application key identifies one logical outbound intent. When no
     * caller key exists, the persisted message itself is the stable identity.
     */
    private function createOnce(
        Conversation $conversation,
        ?string $applicationKey,
        callable $create,
    ): ConversationMessage {
        $key = filled($applicationKey)
            ? 'application:'.hash('sha256', trim((string) $applicationKey))
            : null;

        try {
            return DB::transaction(function () use ($conversation, $key, $create): ConversationMessage {
                if ($key !== null) {
                    $existing = ConversationMessage::query()
                        ->where('organization_id', $conversation->organization_id)
                        ->where('whatsapp_instance_id', $conversation->whatsapp_instance_id)
                        ->where('idempotency_key', $key)
                        ->first();
                    if ($existing) {
                        return $existing;
                    }
                }

                /** @var ConversationMessage $message */
                $message = $create();
                $message->forceFill([
                    'idempotency_key' => $key ?? 'message:'.$message->id,
                ])->save();

                return $message;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($key === null) {
                throw $exception;
            }

            return ConversationMessage::query()
                ->where('organization_id', $conversation->organization_id)
                ->where('whatsapp_instance_id', $conversation->whatsapp_instance_id)
                ->where('idempotency_key', $key)
                ->firstOrFail();
        }
    }

    public function request(ConversationMessage $message): DomainEvent
    {
        $message->loadMissing('conversation');
        $conversation = $message->conversation;

        if ($message->direction === 'outbound' && blank($message->idempotency_key)) {
            $message->forceFill(['idempotency_key' => 'message:'.$message->id])->save();
        }

        if (! OutboundMessageSource::tryFrom((string) $message->outbound_source)
            || ! OutboundMessagePurpose::tryFrom((string) $message->outbound_purpose)
            || ! OutboundMessagePriority::tryFrom((string) $message->outbound_priority)) {
            $historicalIntent = OutboundMessageIntent::fromMessage($message);
            $message->forceFill([
                'outbound_source' => $message->outbound_source ?: $historicalIntent->source->value,
                'outbound_purpose' => $message->outbound_purpose ?: $historicalIntent->purpose->value,
                'outbound_priority' => $message->outbound_priority ?: $historicalIntent->priority->value,
            ])->save();
        }

        if (! $conversation
            || $message->direction !== 'outbound'
            || $message->status !== 'pending'
            || (int) $conversation->organization_id !== (int) $message->organization_id
            || ! OutboundMessageSource::tryFrom((string) $message->outbound_source)
            || ! OutboundMessagePurpose::tryFrom((string) $message->outbound_purpose)
            || ! OutboundMessagePriority::tryFrom((string) $message->outbound_priority)) {
            throw new LogicException('A classified tenant-scoped pending outbound message is required.');
        }

        $message->forceFill([
            'governor_status' => GovernorStatus::Pending->value,
            'governor_reason_code' => null,
            'governor_policy_version' => null,
            'governed_at' => null,
            'sent_at' => null,
        ])->save();

        $event = $this->events->record(
            (int) $message->organization_id,
            (int) $message->conversation_id,
            'message.send_requested',
            ['message_id' => $message->id],
            'send:'.$message->id.':'.($message->payload['retry_count'] ?? 0),
        );

        if (! config('event_engine.enabled')
            && ! in_array($event->fresh()->status, ['completed', 'failed'], true)) {
            // Transitional legacy mode preserves its synchronous response while
            // reusing the exact Dispatch/Governor/Sender boundary. Production's
            // enabled event engine continues through ProcessDomainEvent.
            // DomainEventBus may already have run that handler synchronously;
            // a failed evaluation must not be retried by the same request.
            try {
                $this->tenants->run(
                    (int) $message->organization_id,
                    fn () => $this->dispatch->dispatch($message),
                );
                $event->update(['status' => 'completed', 'error' => null]);
            } catch (DeliveryUncertainException $exception) {
                // The request itself succeeded, but transport acceptance is
                // unknown. Persist the failed event for operator reconciliation
                // without rolling back the durable message intent.
                $event->update(['status' => 'failed', 'error' => $exception::class]);
            } catch (\Throwable $exception) {
                $event->update(['status' => 'failed', 'error' => $exception::class]);
                throw $exception;
            }
        }

        return $event;
    }
}
