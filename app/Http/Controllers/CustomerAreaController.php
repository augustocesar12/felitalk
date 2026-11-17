<?php

namespace App\Http\Controllers;

use App\Models\SubscriptionInvoice;
use App\Services\CustomerEntitlementUsageService;
use App\Services\CustomerUsageMetricsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;
use Throwable;

class CustomerAreaController extends Controller
{
    public function __invoke(
        Request $request,
        CustomerUsageMetricsService $metrics,
        CustomerEntitlementUsageService $entitlementUsage,
    ): View {
        abort_unless($request->user()?->isAdmin(), 403);

        $periods = [
            '7d' => 'Últimos 7 dias',
            '30d' => 'Últimos 30 dias',
            '90d' => 'Últimos 90 dias',
            'current_month' => 'Mês atual',
        ];
        $selectedPeriod = array_key_exists((string) $request->query('period'), $periods)
            ? (string) $request->query('period')
            : '30d';
        $organization = $request->user()->organization;
        $invoices = SubscriptionInvoice::query()
            ->whereHas('subscription', fn ($query) => $query->where('organization_id', $organization->id))
            ->whereIn('status', ['pending', 'paid', 'expired', 'canceled'])
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->latest('id')
            ->limit(12)
            ->get();
        $openInvoiceCount = SubscriptionInvoice::query()
            ->whereHas('subscription', fn ($query) => $query->where('organization_id', $organization->id))
            ->where('status', 'pending')
            ->count();
        $period = $metrics->period($selectedPeriod);
        $commercial = $this->safely(fn () => $entitlementUsage->for($organization), [
            'plan' => null, 'schema_version' => null, 'stale' => false, 'entitlements' => [], 'limits' => [],
        ]);

        return view('customer-area.index', [
            'periods' => $periods,
            'selectedPeriod' => $selectedPeriod,
            'period' => $period,
            'hasMetaEntitlement' => ($commercial['entitlements']['whatsapp_meta'] ?? false) === true
                && data_get($organization->settings, 'feature_entitlements.whatsapp_meta') !== false,
            'commercial' => $commercial,
            'invoices' => $invoices,
            'openInvoiceCount' => $openInvoiceCount,
            'invoicePaymentUrls' => $invoices->mapWithKeys(fn (SubscriptionInvoice $invoice) => [
                $invoice->id => URL::temporarySignedRoute('billing.pay', now()->addDays(10), ['invoice' => $invoice]),
            ]),
            'messageMetrics' => $this->safely(fn () => $metrics->messages((int) $organization->id, $period), [
                'sent' => 0, 'received' => 0, 'total' => 0, 'points' => [], 'max' => 1,
            ]),
            'aiUsage' => $this->safely(fn () => $metrics->aiUsage((int) $organization->id, $period), [
                'calls' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'total_tokens' => 0,
                'estimated_cost_usd' => 0.0, 'has_unpriced_usage' => false, 'by_feature' => [], 'by_model' => [],
            ]),
        ]);
    }

    private function safely(callable $callback, mixed $fallback): mixed
    {
        try {
            return $callback();
        } catch (Throwable $exception) {
            report($exception);

            return $fallback;
        }
    }
}
