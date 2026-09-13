<?php

namespace App\Http\Controllers;

use App\Models\BillingPlan;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\PlatformAuditLog;
use App\Models\PlatformBillingSetting;
use App\Models\SubscriptionInvoice;
use App\Services\Billing\PlatformBillingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

class PlatformBillingController extends Controller
{
    public function index(): View
    {
        $setting = PlatformBillingSetting::query()->latest()->first();
        $plans = BillingPlan::query()->orderBy('amount')->get();
        $subscriptions = OrganizationSubscription::query()
            ->with(['organization', 'plan', 'invoices' => fn ($query) => $query->latest()->limit(3)])
            ->latest()
            ->get();
        $organizations = Organization::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'document', 'email']);

        return view('platform.billing', compact('setting', 'plans', 'subscriptions', 'organizations'));
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'provider' => ['nullable', Rule::in(['asaas', 'pagbank'])],
            'environment' => ['required', Rule::in(['sandbox', 'production'])],
            'base_url' => ['required', 'url:https'],
            'api_token' => ['nullable', 'string', 'min:20'],
            'webhook_secret' => ['nullable', 'string', 'min:32'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        $setting = PlatformBillingSetting::query()->latest()->first();
        $data['provider'] = $data['provider'] ?? $setting?->provider ?? 'asaas';
        $expectedBaseUrl = match ($data['provider']) {
            'asaas' => $data['environment'] === 'sandbox' ? config('services.asaas.sandbox_base_url') : config('services.asaas.base_url'),
            default => $data['environment'] === 'sandbox' ? config('services.pagbank.sandbox_base_url') : config('services.pagbank.base_url'),
        };
        if (rtrim($data['base_url'], '/') !== rtrim((string) $expectedBaseUrl, '/')) {
            return back()->withErrors(['base_url' => 'A Base URL não corresponde ao provedor e ambiente selecionados.']);
        }

        if (! $setting && (blank($data['api_token'] ?? null) || blank($data['webhook_secret'] ?? null))) {
            return back()->withErrors(['api_token' => 'Informe o token e o segredo na primeira configuração.']);
        }

        if (blank($data['api_token'] ?? null)) {
            unset($data['api_token']);
        }
        if (blank($data['webhook_secret'] ?? null)) {
            unset($data['webhook_secret']);
        }

        $data['is_active'] = $request->boolean('is_active');
        if ($setting) {
            $setting->update($data);
        } else {
            $setting = PlatformBillingSetting::query()->create($data);
        }
        $this->audit($request, 'billing.gateway_updated', null, ['environment' => $setting->environment, 'active' => $setting->is_active]);

        return back()->with('success', 'Gateway de assinatura atualizado. Credenciais sensíveis permanecem criptografadas.');
    }

    public function configureWebhook(Request $request, PlatformBillingService $billing): RedirectResponse
    {
        $setting = PlatformBillingSetting::query()->where('is_active', true)->latest()->first();
        if (! $setting) {
            return back()->withErrors(['billing' => 'Ative e salve o gateway antes de configurar o webhook.']);
        }

        try {
            $webhook = $billing->configureAsaasWebhook($setting);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['billing' => $exception->getMessage()]);
        }

        $this->audit($request, 'billing.webhook_configured', null, ['provider' => $setting->provider, 'webhook_id' => $webhook['id'] ?? null]);

        return back()->with('success', 'Confirmação automática configurada no gateway.');
    }

    public function storePlan(Request $request): RedirectResponse
    {
        $data = $this->validatedPlan($request);
        $plan = BillingPlan::query()->create($this->planAttributes($data, $request));
        $this->audit($request, 'billing.plan_created', null, ['plan_id' => $plan->id, 'slug' => $plan->slug, 'amount' => $plan->amount]);

        return back()->with('success', 'Plano de cobrança criado.');
    }

    public function updatePlan(Request $request, BillingPlan $plan): RedirectResponse
    {
        $data = $this->validatedPlan($request, $plan);
        $plan->update($this->planAttributes($data, $request));
        $this->audit($request, 'billing.plan_updated', null, ['plan_id' => $plan->id, 'slug' => $plan->slug, 'amount' => $plan->amount]);

        return back()->with('success', 'Plano atualizado. A alteração vale para as próximas faturas.');
    }

    public function subscribe(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'organization_id' => ['required', 'exists:organizations,id'],
            'billing_plan_id' => ['required', 'exists:billing_plans,id'],
            'auto_renew' => ['nullable', 'boolean'],
        ]);
        $subscription = OrganizationSubscription::query()->updateOrCreate(
            ['organization_id' => $data['organization_id']],
            ['billing_plan_id' => $data['billing_plan_id'], 'auto_renew' => $request->boolean('auto_renew'), 'status' => 'pending']
        );
        $this->audit($request, 'billing.subscription_linked', $subscription->organization_id, [
            'subscription_id' => $subscription->id,
            'plan_id' => $subscription->billing_plan_id,
            'auto_renew' => $subscription->auto_renew,
        ]);

        return back()->with('success', 'Assinatura vinculada. Gere a primeira cobrança PIX.');
    }

    public function updateSubscription(Request $request, OrganizationSubscription $subscription): RedirectResponse
    {
        $data = $request->validate([
            'billing_plan_id' => ['required', 'exists:billing_plans,id'],
            'auto_renew' => ['nullable', 'boolean'],
            'status' => ['required', Rule::in(['pending', 'active', 'past_due', 'suspended', 'canceled'])],
        ]);
        $subscription->update([
            'billing_plan_id' => $data['billing_plan_id'],
            'auto_renew' => $request->boolean('auto_renew'),
            'status' => $data['status'],
        ]);
        $this->audit($request, 'billing.subscription_updated', $subscription->organization_id, [
            'subscription_id' => $subscription->id,
            'plan_id' => $subscription->billing_plan_id,
            'status' => $subscription->status,
            'auto_renew' => $subscription->auto_renew,
        ]);

        return back()->with('success', 'Assinatura atualizada.');
    }

    public function issue(Request $request, OrganizationSubscription $subscription, PlatformBillingService $billing): RedirectResponse
    {
        try {
            $invoice = $billing->issue($subscription);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['billing' => $exception->getMessage()]);
        }

        $this->audit($request, 'billing.invoice_issued', $subscription->organization_id, [
            'subscription_id' => $subscription->id,
            'invoice_id' => $invoice->id,
            'number' => $invoice->number,
            'amount' => $invoice->amount,
        ]);

        return back()
            ->with('success', 'Cobrança PIX gerada com confirmação automática.')
            ->with('payment_link', URL::temporarySignedRoute('billing.pay', now()->addDays(10), ['invoice' => $invoice]));
    }

    public function pay(SubscriptionInvoice $invoice): View
    {
        $invoice->load('subscription.organization', 'subscription.plan');

        return view('billing.pay', compact('invoice'));
    }

    private function validatedPlan(Request $request, ?BillingPlan $plan = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'slug' => ['required', 'alpha_dash', 'max:80', Rule::unique('billing_plans', 'slug')->ignore($plan)],
            'amount' => ['required', 'numeric', 'min:1'],
            'interval' => ['required', Rule::in(['monthly', 'yearly'])],
            'features' => ['nullable', 'string'],
            'limits' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
        ]);
    }

    private function planAttributes(array $data, Request $request): array
    {
        return [
            'name' => $data['name'],
            'slug' => $data['slug'],
            'amount' => (int) round($data['amount'] * 100),
            'interval' => $data['interval'],
            'features' => array_values(array_filter(array_map('trim', explode(',', (string) ($data['features'] ?? ''))))),
            'limits' => $this->limits($data['limits'] ?? ''),
            'is_active' => $request->boolean('is_active'),
        ];
    }

    private function limits(string $value): array
    {
        $result = [];
        foreach (array_filter(array_map('trim', explode(',', $value))) as $item) {
            [$key, $amount] = array_pad(explode(':', $item, 2), 2, null);
            if ($key && is_numeric($amount)) {
                $result[$key] = (int) $amount;
            }
        }

        return $result;
    }

    private function audit(Request $request, string $action, ?int $organizationId, array $metadata): void
    {
        PlatformAuditLog::query()->create([
            'actor_id' => $request->user()?->id,
            'organization_id' => $organizationId,
            'action' => $action,
            'route' => $request->route()?->getName(),
            'http_status' => 302,
            'ip_address' => $request->ip(),
            'metadata' => $metadata,
        ]);
    }
}
