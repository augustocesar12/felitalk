<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessAsaasWebhook;
use App\Models\ConversationPayment;
use App\Services\DigitalSales\DigitalAsaasService;
use App\Services\Payments\AsaasService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AsaasWebhookController extends Controller
{
    public function handle(Request $request, AsaasService $asaas): JsonResponse
    {
        if (str_starts_with((string) $request->input('payment.externalReference', ''), 'digital-')) {
            return app(DigitalAsaasWebhookController::class)($request, app(DigitalAsaasService::class));
        }
        $providerId = trim((string) $request->input('payment.id'));
        $externalReference = trim((string) $request->input('payment.externalReference'));
        if ($providerId === '' && $externalReference === '') {
            return response()->json(['ok' => true, 'ignored' => true]);
        }
        $payment = ConversationPayment::query()
            ->where('provider', 'asaas')
            ->where(function ($query) use ($providerId, $externalReference) {
                if ($providerId !== '') {
                    $query->where('provider_payment_id', $providerId);
                }
                if ($externalReference !== '') {
                    $query->orWhere('external_reference', $externalReference);
                }
            })->latest('id')->first();

        if (! $payment) {
            return response()->json(['ok' => true, 'ignored' => true]);
        }

        $payment->loadMissing('department');
        $configuredSecret = $asaas->settings($payment->department)['webhook_secret'];
        $providedSecret = (string) $request->header('asaas-access-token', '');
        abort_unless($configuredSecret !== '' && $providedSecret !== '' && hash_equals($configuredSecret, $providedSecret), 403);

        ProcessAsaasWebhook::dispatch($payment->id, $request->all());

        return response()->json(['ok' => true, 'payment_id' => $payment->id], 202);
    }
}
