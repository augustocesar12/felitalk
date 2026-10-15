<?php

namespace App\Services\WhatsApp;

use App\Jobs\RetryWhatsappOutboundMessage;
use App\Models\ConversationMessage;
use App\Services\Messaging\OutboundFailureClass;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundRetryPolicy;
use App\Tenancy\TenantContext;

final class OutboundMessageRetryService
{
    public function __construct(
        private readonly OutboundRetryPolicy $policy,
        private readonly MessageService $messages,
        private readonly OutboundIntentService $intents,
        private readonly TenantContext $tenants,
    ) {}

    /** @param array<string, mixed> $failurePayload */
    public function scheduleIfEligible(
        ConversationMessage $message,
        array $failurePayload,
        string $eventType = 'message.auto_retry.scheduled',
    ): bool {
        $classification = $this->policy->classify($failurePayload);
        if ($classification === OutboundFailureClass::Uncertain) {
            $this->markUncertain($message, $failurePayload);

            return false;
        }
        if ($classification !== OutboundFailureClass::Transient
            || ! $this->tenants->hasTenant()
            || $this->tenants->id() !== (int) $message->organization_id) {
            return false;
        }

        $attempt = ((int) data_get($message->payload, 'auto_retry.attempts', 0)) + 1;
        if ($attempt > $this->policy->maximumAttempts()) {
            return false;
        }

        $delaySeconds = $this->policy->delayForAttempt($attempt);
        $payload = $message->payload ?? [];
        $payload['delivery_uncertain'] = false;
        $payload['requires_reconciliation'] = false;
        $payload['failure_class'] = OutboundFailureClass::Transient->value;
        $payload['auto_retry'] = [
            'attempts' => $attempt,
            'max_attempts' => $this->policy->maximumAttempts(),
            'scheduled' => true,
            'last_delay_seconds' => $delaySeconds,
            'scheduled_at' => now()->toISOString(),
        ];
        $message->forceFill(['payload' => $payload])->save();

        $message->conversation?->events()->create([
            'organization_id' => $message->organization_id,
            'department_id' => $message->department_id,
            'event_type' => $eventType,
            'description' => 'Reenvio automatico agendado apos falha transitoria comprovadamente segura.',
            'metadata' => [
                'message_id' => $message->id,
                'attempt' => $attempt,
                'delay_seconds' => $delaySeconds,
                'idempotency_key' => $message->idempotency_key,
            ],
        ]);

        dispatch((new RetryWhatsappOutboundMessage($message->id, (int) $message->organization_id))
            ->onConnection($this->retryConnection())
            ->delay(now()->addSeconds($delaySeconds)));

        return true;
    }

    public function processRetry(ConversationMessage $message): void
    {
        $message->refresh();
        if ($message->direction !== 'outbound'
            || $message->status !== 'failed'
            || ($message->payload['delivery_uncertain'] ?? false)
            || data_get($message->payload, 'failure_class') !== OutboundFailureClass::Transient->value) {
            return;
        }

        $payload = $message->payload ?? [];
        $payload['auto_retry'] = array_merge($payload['auto_retry'] ?? [], [
            'scheduled' => false,
            'in_progress_at' => now()->toISOString(),
        ]);
        $message->forceFill(['payload' => $payload])->save();
        $this->messages->markAsPendingRetry($message);

        $this->intents->request($message->refresh());
    }

    /** @param array<string, mixed> $failurePayload */
    public function markUncertain(ConversationMessage $message, array $failurePayload = []): void
    {
        $payload = $message->payload ?? [];
        $payload['delivery_uncertain'] = true;
        $payload['requires_reconciliation'] = true;
        $payload['failure_class'] = OutboundFailureClass::Uncertain->value;
        $payload['uncertain_failure'] = array_filter([
            'status' => $failurePayload['status'] ?? null,
            'at' => now()->toISOString(),
        ], static fn ($value) => $value !== null);
        $message->forceFill(['status' => 'sending', 'payload' => $payload])->save();
    }

    /** @param array<string, mixed> $failurePayload */
    public function failureClass(array $failurePayload): string
    {
        return match ($this->policy->classify($failurePayload)) {
            OutboundFailureClass::Definitive => 'permanent_failure',
            OutboundFailureClass::Transient => 'retryable_safe',
            OutboundFailureClass::Uncertain => 'outcome_unknown',
        };
    }

    private function retryConnection(): string
    {
        $connection = (string) config('queue.default', 'database');

        return $connection === 'sync' ? 'database' : $connection;
    }
}
