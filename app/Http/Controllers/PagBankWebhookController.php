<?php

namespace App\Http\Controllers;

use App\Models\ConversationPayment;
use App\Services\Payments\PagBankService;
use App\Services\Payments\PaymentFlowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PagBankWebhookController extends Controller
{
    public function __construct(
        private readonly PaymentFlowService $paymentFlowService,
        private readonly PagBankService $pagBankService,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $payload = $request->all();
        $chargeStatuses = collect($payload['charges'] ?? [])
            ->filter(fn ($charge) => is_array($charge))
            ->pluck('status')
            ->filter()
            ->values()
            ->all();

        Log::info('PagBank webhook received.', [
            'content_type' => $request->header('Content-Type'),
            'content_length' => strlen($request->getContent()),
            'input_keys' => array_keys($payload),
            'order_id' => $payload['id'] ?? null,
            'reference_id' => $payload['reference_id'] ?? null,
            'top_level_status' => $payload['status'] ?? null,
            'charge_statuses' => $chargeStatuses,
            'product_origin' => $request->header('X-Product-Origin'),
            'product_id' => $request->header('X-Product-Id'),
        ]);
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
        $status = strtoupper((string) ($charge['status'] ?? $payload['status'] ?? ''));

        if ($status === 'PAID') {
            $this->paymentFlowService->markPaymentAsPaid($payment, $payload);
        } elseif (in_array($status, ['DECLINED', 'CANCELED', 'EXPIRED', 'REFUNDED'], true)) {
            $inactiveStatus = match ($status) {
                'EXPIRED' => 'expired',
                'CANCELED' => $payment->status === 'paid' ? 'refunded' : 'canceled',
                'REFUNDED' => 'refunded',
                default => 'failed',
            };
            $this->paymentFlowService->markPaymentAsInactive(
                $payment,
                $inactiveStatus,
                $payload
            );
        }

        $responsePayload = ['ok' => true];
        Log::info('PagBank webhook processed.', [
            'payment_id' => $payment->id,
            'conversation_id' => $payment->conversation_id,
            'event_cart_id' => $payment->event_cart_id,
            'provider_payment_id' => $payment->provider_payment_id,
            'received_status' => $status,
            'payment_status' => $payment->fresh()->status,
        ]);
        $this->pagBankService->storeWebhookHomologationArtifacts(
            $payment,
            $request->method(),
            $request->fullUrl(),
            $request->headers->all(),
            $payload,
            200,
            $responsePayload,
            $status
        );

        return response()->json($responsePayload);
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
        $configuredSecret = $payment->department ? $this->pagBankService->settings($payment->department)['webhook_secret'] : '';

        if ($configuredSecret === '') {
            return true;
        }

        $providedSecret = trim((string) ($request->query('secret', $request->header('X-Webhook-Secret', ''))));

        return hash_equals($configuredSecret, $providedSecret);
    }
}
