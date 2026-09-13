<?php

namespace App\Jobs;

use App\Models\ConversationPayment;
use App\Services\Payments\AsaasService;
use App\Services\Payments\PaymentFlowService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessAsaasWebhook implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [10, 60, 300];

    public function __construct(public readonly int $paymentId, public readonly array $payload)
    {
        $this->onQueue('payments');
    }

    public function handle(PaymentFlowService $payments, AsaasService $asaas): void
    {
        $payment = ConversationPayment::query()->find($this->paymentId);
        if (! $payment || $payment->provider !== 'asaas') {
            return;
        }

        $event = strtoupper((string) ($this->payload['event'] ?? ''));
        if ($event === 'PAYMENT_RECEIVED') {
            $payments->markPaymentAsPaid($payment, $this->payload);
            $asaas->scheduleFiscalDocument($payment->fresh());
        } elseif ($event === 'PAYMENT_OVERDUE') {
            $payments->markPaymentAsInactive($payment, 'expired', $this->payload);
        } elseif (in_array($event, ['PAYMENT_DELETED', 'PAYMENT_REFUNDED', 'PAYMENT_REFUND_IN_PROGRESS'], true)) {
            $payments->markPaymentAsInactive($payment, $event === 'PAYMENT_DELETED' ? 'canceled' : 'refunded', $this->payload);
        } elseif ($event === 'PAYMENT_REPROVED_BY_RISK_ANALYSIS') {
            $payments->markPaymentAsInactive($payment, 'failed', $this->payload);
        }
    }
}
