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
        $safetyRecorded = false;
        try {
            if (config('message_governor.anti_loop.mode') === 'enforce' && app(AntiLoopPolicy::class)->appliesTo($intent)) {
                $safetyDecision = DB::transaction(function () use ($intent, $message, &$safetyRecorded): ?GovernorDecision {
                    Conversation::query()->whereKey($intent->conversationId)
                        ->where('organization_id', $intent->organizationId)
                        ->where('whatsapp_instance_id', $intent->whatsappInstanceId)
                        ->lockForUpdate()->firstOrFail();
                    $decision = $this->safetyRevalidator->evaluate($intent);
                    if ($decision?->type === GovernorDecisionType::Suppress) {
                        $this->governorDecisions->record($message, $intent, $decision);
                        $safetyRecorded = true;
                    }

                    return $decision;
                }, 1);
            } else {
                $safetyDecision = $this->safetyRevalidator->evaluate($intent);
            }
        } catch (\Throwable $exception) {
            // No adapter has been entered yet. Restore only this claimed message;
            // a crashed worker with no such marker remains 'sending' for review.
            $payload = $message->payload ?? [];
            $attempts = ((int) data_get($payload, 'governor_failure.attempts', 0)) + 1;
            $maximum = max(1, (int) config('message_governor.retry.max_attempts', 2));
            $payload['governor_failure'] = [
                'attempts' => $attempts,
                'max_attempts' => $maximum,
                'stage' => 'safety_revalidation_failed',
                'last_failed_at' => now()->toISOString(),
            ];
            $restored = ConversationMessage::query()->whereKey($message->id)
                ->where('organization_id', $intent->organizationId)
                ->where('conversation_id', $intent->conversationId)
                ->where('whatsapp_instance_id', $intent->whatsappInstanceId)
                ->where('status', 'sending')->where('send_attempts', $message->send_attempts)
                ->whereNull('external_message_id')->whereNull('deleted_at')
                ->update([
                    'status' => 'pending',
                    'governor_status' => GovernorStatus::EvaluationFailed->value,
                    'governor_reason_code' => $attempts >= $maximum
                        ? GovernorReasonCode::PolicyEvaluationExhausted->value
                        : GovernorReasonCode::PolicyEvaluationFailed->value,
                    'governed_at' => now(),
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                ]);
            if ($restored !== 1) {
                Log::error('Pre-provider claim could not be restored; reconciliation required.', [
                    'event' => 'message_governor.claim_restore_failed',
                    'organization_id' => $intent->organizationId,
                    'conversation_id' => $intent->conversationId,
                    'whatsapp_instance_id' => $intent->whatsappInstanceId,
                    'message_id' => $intent->messageId,
                ]);
            }
            Log::error('Message Governor safety revalidation failed before provider dispatch.', [
                'event' => 'message_governor.safety_revalidation_failed',
                'organization_id' => $intent->organizationId,
                'conversation_id' => $intent->conversationId,
                'whatsapp_instance_id' => $intent->whatsappInstanceId,
                'message_id' => $intent->messageId,
                'exception' => $exception::class,
            ]);
            throw $exception;
        }
        if ($safetyDecision?->type === GovernorDecisionType::Suppress) {
            if (! $safetyRecorded) {
                $this->governorDecisions->record($message, $intent, $safetyDecision);
            }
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
        try {
            DB::transaction(function () use ($message, $response, $conversation, $instance, &$deliveryUncertain) {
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
                            'message' => $instance->isCloudApiProvider()
                                ? 'A Meta WhatsApp Cloud API recusou o envio da mensagem.'
                                : 'A Evolution Go recusou o envio da mensagem.',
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
        } catch (\Throwable $exception) {
            // Transport has already returned. A failed local commit never proves
            // that the provider did not accept the message.
            try {
                app(OutboundMessageRetryService::class)->markUncertain($message, []);
            } catch (\Throwable $markingFailure) {
                Log::error('Accepted provider result could not be marked uncertain.', [
                    'event' => 'message_governor.provider_result_persistence_failed',
                    'organization_id' => $message->organization_id,
                    'conversation_id' => $message->conversation_id,
                    'whatsapp_instance_id' => $message->whatsapp_instance_id,
                    'message_id' => $message->id,
                    'exception' => $markingFailure::class,
                ]);
            }
            throw $exception;
        }
        if ($deliveryUncertain) {
            throw new DeliveryUncertainException((int) $message->id);
        }
    }
}
