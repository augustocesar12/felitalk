<?php

namespace App\Http\Controllers;

use App\Models\ConversationPayment;
use App\Services\Payments\PaymentFlowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PagBankWebhookController extends Controller
{
    public function __construct(
        private readonly PaymentFlowService $paymentFlowService,
    ) {
    }

    public function handle(Request $request): JsonResponse
    {
        $payload = $request->all();
        $payment = $this->resolvePayment($payload);

        if (! $payment) {
            Log::warning('PagBank webhook received for unknown payment.', [
                'order_id' => $payload['id'] ?? null,
                'reference_id' => $payload['reference_id'] ?? null,
            ]);

            return response()->json(['ok' => true]);
        }

        $payment->loadMissing(['department']);

        if (! $this->passesSharedSecret($request, $payment)) {
            Log::warning('PagBank webhook rejected due to invalid shared secret.', [
                'payment_id' => $payment->id,
                'department_id' => $payment->department_id,
            ]);

            return response()->json(['message' => 'invalid shared secret'], 403);
        }

        $charges = collect($payload['charges'] ?? [])->filter(fn ($charge) => is_array($charge));
        $charge = $charges->first();
        $status = strtoupper((string) ($charge['status'] ?? ''));

        if ($status === 'PAID') {
            $this->paymentFlowService->markPaymentAsPaid($payment, $payload);
        } elseif (in_array($status, ['DECLINED', 'CANCELED'], true)) {
            $payment->forceFill([
                'status' => $status === 'CANCELED' ? 'canceled' : 'failed',
                'provider_payload' => array_merge($payment->provider_payload ?? [], [
                    'last_webhook' => $payload,
                ]),
            ])->save();
        }

        return response()->json(['ok' => true]);
    }

    private function resolvePayment(array $payload): ?ConversationPayment
    {
        $orderId = trim((string) ($payload['id'] ?? ''));
        $referenceId = trim((string) ($payload['reference_id'] ?? ''));

        return ConversationPayment::query()
            ->where('provider', 'pagbank')
            ->when(
                $orderId !== '',
                fn ($query) => $query->where(function ($innerQuery) use ($orderId, $referenceId) {
                    $innerQuery->where('provider_payment_id', $orderId);

                    if ($referenceId !== '') {
                        $innerQuery->orWhere('external_reference', $referenceId);
                    }
                }),
                fn ($query) => $query->when(
                    $referenceId !== '',
                    fn ($innerQuery) => $innerQuery->where('external_reference', $referenceId)
                )
            )
            ->latest('id')
            ->first();
    }

    private function passesSharedSecret(Request $request, ConversationPayment $payment): bool
    {
        $configuredSecret = trim((string) (($payment->department?->payment_settings ?? [])['webhook_secret'] ?? ''));

        if ($configuredSecret === '') {
            return true;
        }

        $providedSecret = trim((string) ($request->query('secret', $request->header('X-Webhook-Secret', ''))));

        return hash_equals($configuredSecret, $providedSecret);
    }
}
