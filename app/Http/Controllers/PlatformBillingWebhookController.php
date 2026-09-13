<?php

namespace App\Http\Controllers;

use App\Models\PlatformBillingSetting;
use App\Services\Billing\PlatformBillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlatformBillingWebhookController extends Controller
{
    public function handle(Request $request, PlatformBillingService $billing): JsonResponse
    {
        $setting = PlatformBillingSetting::query()->where('is_active', true)->latest()->first();
        $providedSecret = (string) $request->query('secret', $request->header('X-Webhook-Secret', ''));

        abort_unless($setting && $providedSecret !== '' && hash_equals($setting->webhook_secret, $providedSecret), 403);

        $invoice = $billing->processPagBank($request->all());

        return response()->json(['ok' => true, 'invoice_id' => $invoice?->id]);
    }

    public function handleAsaas(Request $request, PlatformBillingService $billing): JsonResponse
    {
        $setting = PlatformBillingSetting::query()->where('provider', 'asaas')->where('is_active', true)->latest()->first();
        $providedSecret = (string) $request->header('asaas-access-token', '');
        abort_unless($setting && $providedSecret !== '' && hash_equals($setting->webhook_secret, $providedSecret), 403);

        $invoice = $billing->processAsaas($request->all());

        return response()->json(['ok' => true, 'invoice_id' => $invoice?->id]);
    }
}
