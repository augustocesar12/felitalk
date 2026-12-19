<?php

namespace App\Http\Controllers;

use App\Models\DigitalOrder;
use App\Services\DigitalSales\DigitalAsaasService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DigitalAsaasWebhookController extends Controller
{
    public function __invoke(Request $request, DigitalAsaasService $asaas): JsonResponse
    {
        $reference = (string) $request->input('payment.externalReference', '');
        $paymentId = (string) $request->input('payment.id', '');
        if (! str_starts_with($reference, 'digital-') || $paymentId === '') {
            return response()->json(['ok' => true, 'ignored' => true]);
        }
        $order = DigitalOrder::where('public_id', substr($reference, 8))->where('payment_provider', 'asaas')->first();
        abort_unless($order, 404);
        $asaas->handleWebhook($order, (string) $request->header('asaas-access-token', ''), $paymentId);

        return response()->json(['ok' => true]);
    }
}
