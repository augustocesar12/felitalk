<?php

namespace App\Services\Messaging;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\ConversationAttachmentService;
use App\Services\WhatsApp\MessageService;
use App\Services\WhatsApp\OutboundMessageRetryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OutboundMessageSender
{
    public function __construct(
        private readonly MessagingProviderRegistry $providers,
        private readonly ConversationAttachmentService $attachments,
        private readonly MessageService $messages,
        private readonly MessagingAccessPolicy $access,
        private readonly OutboundRetryPolicy $retryPolicy,
        private readonly DispatchSafetyRevalidator $safetyRevalidator,
        private readonly GovernorDecisionRecorder $governorDecisions,
    ) {}

    public function send(ConversationMessage $message): void
    {
        $complete = $this->claim($message);
        $complete?->__invoke();
    }

    /**
     * Claims without contacting the provider. The returned one-shot closure must
     * run only after any surrounding database transaction commits.
     */
    public function claim(ConversationMessage $message): ?\Closure
    {
        $message->refresh();
        if ($message->status !== 'pending' || $message->deleted_at) {
            return null;
        }
        $message->loadMissing('conversation.contact', 'conversation.whatsappInstance');
        $conversation = $message->conversation;
        $instance = $conversation?->whatsappInstance;
        if (! $conversation || ! $instance || $instance->organization_id !== $message->organization_id
            || $conversation->organization_id !== $message->organization_id || ! $instance->canSendOutboundMessages()) {
            throw new \RuntimeException('Inactive WhatsApp instance.');
        }
        if (! $this->access->allows($instance, true)) {
            $this->messages->markAsFailed($message, ['reason' => 'plan_denied']);

            return null;
        }
        // A crash after transport must not cause a second send. Operator reconciles 'sending'.
        $claimed = ConversationMessage::whereKey($message->id)
            ->where('organization_id', $message->organization_id)
            ->where('whatsapp_instance_id', $message->whatsapp_instance_id)
            ->where('status', 'pending')
            ->whereNull('deleted_at')
            ->update([
                'status' => 'sending',
                'send_attempts' => DB::raw('send_attempts + 1'),
                'last_send_attempt_at' => now(),
            ]);
        if (! $claimed) {
            Log::info('Outbound message claim rejected.', [
                'event' => 'outbound_message.claim_rejected',
                'organization_id' => $message->organization_id,
                'whatsapp_instance_id' => $message->whatsapp_instance_id,
                'message_id' => $message->id,
                'idempotency_key' => $message->idempotency_key,
            ]);

            return null;
        }
        $message->refresh();
        Log::info('Outbound message claim acquired.', [
            'event' => 'outbound_message.claim_acquired',
            'organization_id' => $message->organization_id,
            'whatsapp_instance_id' => $message->whatsapp_instance_id,
            'message_id' => $message->id,
            'idempotency_key' => $message->idempotency_key,
            'attempt' => $message->send_attempts,
        ]);

        $completed = false;

        return function () use ($message, $conversation, $instance, &$completed): void {
            if ($completed) {
                return;
            }
            $completed = true;
            $this->sendClaimed($message, $conversation, $instance);
        };
    }

    private function sendClaimed(ConversationMessage $message, Conversation $conversation, WhatsappInstance $instance): void
    {
        $intent = OutboundMessageIntent::fromMessage($message);
        $safetyDecision = $this->safetyRevalidator->evaluate($intent);
        if ($safetyDecision?->type === GovernorDecisionType::Suppress) {
            $this->governorDecisions->record($message, $intent, $safetyDecision);
            Log::notice('Outbound message suppressed at the provider boundary.', [
                'event' => $safetyDecision->reason === GovernorReasonCode::HumanPrecedence
                    ? 'message_governor.human_precedence_suppressed'
                    : 'message_governor.dispatch_suppressed',
                'organization_id' => $intent->organizationId,
                'conversation_id' => $intent->conversationId,
                'whatsapp_instance_id' => $intent->whatsappInstanceId,
                'message_id' => $intent->messageId,
                'source' => $intent->source->value,
                'purpose' => $intent->purpose->value,
                'reason' => $safetyDecision->reason->value,
                'policy_version' => $safetyDecision->policyVersion,
            ]);

            return;
        }
        try {
            $phone = (string) ($conversation->contact?->phone ?? $message->contact_phone);
            $media = $message->message_type === 'text'
                ? null
                : MediaReference::fromAttachment($this->attachments->resolveAttachmentOrFail($message));
            $outbound = OutboundMessageDTO::fromMessage($message, $instance, $phone, $media);
            $response = $this->providers->forInstance($instance)->send($outbound)->toArray();
        } catch (\Throwable $e) {
            app(OutboundMessageRetryService::class)->markUncertain($message, [
                'exception' => $e::class,
            ]);
            throw $e;
        }
        $deliveryUncertain = false;
        DB::transaction(function () use ($message, $response, $conversation, &$deliveryUncertain) {
            $service = $this->messages;
            $failureClass = null;
            if ($response['ok'] ?? false) {
                $service->markAsSent($message, $response);
                $message->update(['sent_at' => now()]);
                if (! data_get($message->payload, 'preserve_conversation_last_message', false)) {
                    $conversation->update(['last_message' => mb_substr((string) $message->body, 0, 255), 'last_message_at' => now()]);
                }
            } else {
                $failureClass = $this->retryPolicy->classify($response);
                if ($failureClass === OutboundFailureClass::Uncertain) {
                    app(OutboundMessageRetryService::class)->markUncertain($message, $response);
                    $deliveryUncertain = true;
                } else {
                    $service->markAsFailed($message, [
                        'status' => $response['status'] ?? null,
                        'reason' => 'provider_rejected',
                        'failure_class' => $failureClass->value,
                    ]);
                    $message->update(['payload' => array_merge($message->payload ?? [], [
                        'failure_class' => $failureClass->value,
                        'delivery_uncertain' => false,
                        'requires_reconciliation' => false,
                    ])]);
                    if ($failureClass === OutboundFailureClass::Transient) {
                        app(OutboundMessageRetryService::class)->scheduleIfEligible($message->refresh(), $response);
                    }
                }
            }
            $type = ($response['ok'] ?? false)
                ? 'message.sent'
                : ($failureClass === OutboundFailureClass::Uncertain ? 'message.delivery_uncertain' : 'message.failed');
            $deliveryEvent = app(DomainEventBus::class)->record($message->organization_id, $conversation->id, $type,
                ['message_id' => $message->id, 'status' => $message->status], $type.':'.$message->id.':'.($message->payload['retry_count'] ?? 0));
            if (! config('event_engine.enabled')) {
                // The synchronous compatibility path has already applied the
                // delivery effect; do not leave a nested event blocking the next inbound event.
                $deliveryEvent->update(['status' => 'completed', 'error' => null]);
            }
        });
        if ($deliveryUncertain) {
            throw new DeliveryUncertainException((int) $message->id);
        }
    }
}
