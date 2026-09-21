<?php

namespace App\Services\Billing;

use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\OrganizationSubscription;
use App\Models\PlatformAlert;
use App\Models\PlatformBillingSetting;
use App\Models\SubscriptionInvoice;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PlatformBillingService
{
    public function issue(OrganizationSubscription $subscription, int $dueDays = 5): SubscriptionInvoice
    {
        $setting = PlatformBillingSetting::query()->where('is_active', true)->latest()->first();
        if (! $setting) {
            throw new RuntimeException('Ative e configure o gateway de cobrança da plataforma antes de emitir a cobrança.');
        }

        $subscription->loadMissing(['organization', 'plan']);
        $organization = $subscription->organization;
        $document = preg_replace('/\D+/', '', (string) $organization->document);
        $phone = $this->normalizePhone((string) $organization->phone);

        if (! $organization->email || ! in_array(strlen($document), [11, 14], true) || ! $phone) {
            throw new RuntimeException('A empresa precisa de e-mail, telefone celular e CPF/CNPJ válidos para gerar a cobrança.');
        }

        $start = $subscription->current_period_end?->isFuture()
            ? $subscription->current_period_end->copy()->startOfDay()
            : now()->startOfDay();
        $end = $subscription->plan->interval === 'yearly'
            ? $start->copy()->addYear()
            : $start->copy()->addMonth();

        [$invoice, $shouldRequestProvider] = DB::transaction(function () use ($subscription, $start, $end, $dueDays, $setting) {
            $lockedSubscription = OrganizationSubscription::query()
                ->whereKey($subscription->id)
                ->lockForUpdate()
                ->firstOrFail();
            $existing = $lockedSubscription->invoices()
                ->whereDate('period_start', $start->toDateString())
                ->first();

            if ($existing && in_array($existing->status, ['paid', 'pending'], true) && filled($existing->pix_copy_paste)) {
                return [$existing, false];
            }

            if ($existing?->status === 'processing') {
                throw new RuntimeException('Esta cobrança já está sendo criada. Aguarde alguns segundos e atualize a página.');
            }

            $reference = 'saas-'.Str::uuid();
            $attributes = [
                'number' => 'FT-'.now()->format('Ym').'-'.Str::upper(Str::random(8)),
                'status' => 'processing',
                'amount' => $lockedSubscription->plan()->value('amount'),
                'period_start' => $start,
                'period_end' => $end,
                'due_at' => now()->addDays($dueDays),
                'provider' => $setting->provider,
                'provider_payment_id' => null,
                'external_reference' => $reference,
                'pix_copy_paste' => null,
                'payment_token_hash' => hash('sha256', Str::random(64)),
                'provider_payload' => null,
                'paid_at' => null,
            ];

            if ($existing) {
                $existing->update($attributes);

                return [$existing->fresh(), true];
            }

            return [$lockedSubscription->invoices()->create($attributes), true];
        });

        if (! $shouldRequestProvider) {
            return $invoice;
        }

        if ($setting->provider === 'asaas') {
            return $this->issueAsaas($setting, $subscription, $invoice, $organization, $document, $phone);
        }

        $payload = [
            'reference_id' => $invoice->external_reference,
            'customer' => [
                'name' => $organization->legal_name ?: $organization->name,
                'email' => $organization->email,
                'tax_id' => $document,
                'phones' => [[
                    'country' => $phone['country'],
                    'area' => $phone['area'],
                    'number' => $phone['number'],
                    'type' => 'MOBILE',
                ]],
            ],
            'items' => [[
                'reference_id' => $subscription->plan->slug,
                'name' => 'Assinatura FeliTalk - '.$subscription->plan->name,
                'quantity' => 1,
                'unit_amount' => $invoice->amount,
            ]],
            'charges' => [[
                'reference_id' => $invoice->external_reference,
                'description' => Str::limit('Assinatura FeliTalk - '.$subscription->plan->name, 64, ''),
                'amount' => ['value' => $invoice->amount, 'currency' => 'BRL'],
                'payment_method' => [
                    'type' => 'PIX',
                    'pix' => ['expiration_date' => $invoice->due_at->toIso8601String()],
                ],
            ]],
            'notification_urls' => [route('webhooks.platform-billing.pagbank', ['secret' => $setting->webhook_secret])],
        ];

        try {
            $response = Http::withToken($setting->api_token)
                ->withHeaders(['x-idempotency-key' => $invoice->external_reference])
                ->acceptJson()
                ->asJson()
                ->connectTimeout(8)
                ->timeout(30)
                ->post(rtrim($setting->base_url, '/').'/orders', $payload);
        } catch (Throwable $exception) {
            report($exception);
            $invoice->update(['status' => 'failed', 'provider_payload' => ['error' => 'connection']]);
            $this->alert($subscription, $invoice, 'Falha de conexão ao emitir cobrança PIX.');

            throw new RuntimeException('Falha de conexão com o PagBank. A fatura pode ser reprocessada com segurança.');
        }

        $body = $response->json() ?? [];
        $pix = data_get($body, 'charges.0.qr_code.text') ?? data_get($body, 'qr_codes.0.text');

        if (! $response->successful() || ! $pix) {
            $invoice->update([
                'status' => 'failed',
                'provider_payload' => ['http_status' => $response->status(), 'error_code' => data_get($body, 'error_messages.0.code')],
            ]);
            $this->alert($subscription, $invoice, 'PagBank recusou a emissão da cobrança PIX.');

            throw new RuntimeException('PagBank recusou a criação da cobrança PIX (HTTP '.$response->status().').');
        }

        $invoice->update([
            'status' => 'pending',
            'provider_payment_id' => $body['id'] ?? null,
            'pix_copy_paste' => $pix,
            'provider_payload' => ['id' => $body['id'] ?? null, 'created_at' => $body['created_at'] ?? null],
        ]);

        return $invoice->fresh();
    }

    public function processAsaas(array $payload): ?SubscriptionInvoice
    {
        $reference = (string) data_get($payload, 'payment.externalReference', '');
        $providerId = (string) data_get($payload, 'payment.id', '');
        if ($reference === '' && $providerId === '') {
            return null;
        }
        $invoice = SubscriptionInvoice::query()
            ->where('provider', 'asaas')
            ->where(function ($query) use ($reference, $providerId) {
                if ($reference !== '') {
                    $query->where('external_reference', $reference);
                }
                if ($providerId !== '') {
                    $query->orWhere('provider_payment_id', $providerId);
                }
            })
            ->first();

        if (! $invoice) {
            return null;
        }

        $event = strtoupper((string) ($payload['event'] ?? ''));
        if ($event === 'PAYMENT_RECEIVED') {
            $this->markInvoicePaid($invoice, $payload, data_get($payload, 'payment.id'));
        } elseif (in_array($event, ['PAYMENT_OVERDUE', 'PAYMENT_DELETED', 'PAYMENT_REFUNDED', 'PAYMENT_REFUND_IN_PROGRESS', 'PAYMENT_REPROVED_BY_RISK_ANALYSIS'], true)) {
            $status = match ($event) {
                'PAYMENT_OVERDUE' => 'expired',
                'PAYMENT_DELETED' => 'canceled',
                'PAYMENT_REFUNDED', 'PAYMENT_REFUND_IN_PROGRESS' => 'refunded',
                default => 'declined',
            };
            $invoice->update(['status' => $status]);
            if ($status === 'refunded') {
                $invoice->subscription()->update(['status' => 'past_due', 'grace_until' => now()->addDays(7)]);
            }
        }

        return $invoice->fresh();
    }

    /** @return array<string, mixed> */
    public function configureAsaasWebhook(PlatformBillingSetting $setting): array
    {
        if ($setting->provider !== 'asaas') {
            throw new RuntimeException('A confirmação automática desta ação está disponível para o Asaas.');
        }

        $url = route('webhooks.platform-billing.asaas');
        $client = $this->asaasRequest($setting);
        $list = $client->get('/webhooks');
        if (! $list->successful()) {
            throw new RuntimeException('Não foi possível consultar os webhooks existentes no Asaas.');
        }
        $existing = collect(data_get($list->json(), 'data', []))->firstWhere('url', $url);
        $payload = [
            'name' => 'FeliTalk - Assinaturas',
            'url' => $url,
            'email' => config('mail.from.address'),
            'enabled' => true,
            'interrupted' => false,
            'authToken' => $setting->webhook_secret,
            'sendType' => 'SEQUENTIALLY',
            'events' => ['PAYMENT_RECEIVED', 'PAYMENT_OVERDUE', 'PAYMENT_DELETED', 'PAYMENT_REFUNDED', 'PAYMENT_REFUND_IN_PROGRESS', 'PAYMENT_REPROVED_BY_RISK_ANALYSIS'],
        ];
        $response = filled($existing['id'] ?? null)
            ? $client->put('/webhooks/'.$existing['id'], $payload)
            : $client->post('/webhooks', $payload);

        if (! $response->successful()) {
            throw new RuntimeException('O Asaas recusou o cadastro do webhook (HTTP '.$response->status().').');
        }

        return $response->json() ?? [];
    }

    public function processPagBank(array $payload): ?SubscriptionInvoice
    {
        $reference = (string) ($payload['reference_id'] ?? '');
        $providerId = (string) ($payload['id'] ?? '');
        $query = SubscriptionInvoice::query();

        if ($reference !== '') {
            $query->where('external_reference', $reference);
        } elseif ($providerId !== '') {
            $query->where('provider_payment_id', $providerId);
        } else {
            return null;
        }

        $invoice = $query->first();
        if (! $invoice) {
            return null;
        }

        $status = strtoupper((string) ($payload['charges'][0]['status'] ?? $payload['status'] ?? ''));
        if ($status === '') {
            return $invoice;
        }

        DB::transaction(function () use ($invoice, $status, $payload) {
            $lockedInvoice = SubscriptionInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($status === 'PAID') {
                if ($lockedInvoice->status === 'paid') {
                    return;
                }

                $lockedInvoice->update([
                    'status' => 'paid',
                    'paid_at' => now(),
                    'provider_payload' => array_merge($lockedInvoice->provider_payload ?? [], [
                        'paid' => true,
                        'charge_id' => data_get($payload, 'charges.0.id'),
                    ]),
                ]);
                $subscription = OrganizationSubscription::query()->whereKey($lockedInvoice->organization_subscription_id)->lockForUpdate()->firstOrFail();
                $subscription->update([
                    'status' => 'active',
                    'current_period_start' => $lockedInvoice->period_start,
                    'current_period_end' => $lockedInvoice->period_end,
                    'grace_until' => null,
                ]);
                $this->applyPaidPlan($subscription->fresh(['organization', 'plan']));

                return;
            }

            $mappedStatus = [
                'DECLINED' => 'declined',
                'CANCELED' => 'canceled',
                'EXPIRED' => 'expired',
                'REFUNDED' => 'refunded',
            ][$status] ?? null;

            if ($mappedStatus) {
                $lockedInvoice->update(['status' => $mappedStatus]);
                if ($status === 'REFUNDED') {
                    $lockedInvoice->subscription()->update(['status' => 'past_due', 'grace_until' => now()->addDays(7)]);
                }
            }
        });

        return $invoice->fresh();
    }

    private function applyPaidPlan(OrganizationSubscription $subscription): void
    {
        $organization = $subscription->organization;
        if (OrganizationLicense::query()->where('organization_id', $organization->id)->exists() || ! $organization->usesLegacyLocalLicensing()) {
            return;
        }

        $settings = $organization->settings ?? [];
        $overrides = $settings['feature_overrides'] ?? [];
        foreach ($settings['billing_feature_overrides'] ?? [] as $feature) {
            unset($overrides[$feature]);
        }

        $billingFeatures = array_values(array_unique($subscription->plan->features ?? []));
        foreach ($billingFeatures as $feature) {
            $overrides[$feature] = true;
        }

        $settings['feature_overrides'] = $overrides;
        $settings['billing_feature_overrides'] = $billingFeatures;
        $organization->update([
            'plan' => $subscription->plan->slug === Organization::PLAN_ESSENTIAL ? Organization::PLAN_ESSENTIAL : Organization::PLAN_PRO,
            'settings' => $settings,
        ]);
    }

    public function revokeLegacyPlan(OrganizationSubscription $subscription): void
    {
        $subscription->loadMissing('organization');
        $organization = $subscription->organization;
        if (! $organization->usesLegacyLocalLicensing() || OrganizationLicense::query()->where('organization_id', $organization->id)->exists()) {
            return;
        }

        $settings = $organization->settings ?? [];
        $overrides = $settings['feature_overrides'] ?? [];
        foreach ($settings['billing_feature_overrides'] ?? [] as $feature) {
            unset($overrides[$feature]);
        }
        $settings['feature_overrides'] = $overrides;
        $settings['billing_feature_overrides'] = [];
        $organization->update(['plan' => Organization::PLAN_ESSENTIAL, 'settings' => $settings]);
    }

    private function issueAsaas(
        PlatformBillingSetting $setting,
        OrganizationSubscription $subscription,
        SubscriptionInvoice $invoice,
        Organization $organization,
        string $document,
        array $phone,
    ): SubscriptionInvoice {
        try {
            $client = $this->asaasRequest($setting);
            $lookup = $client->get('/customers', ['cpfCnpj' => $document, 'limit' => 1]);
            $customerId = data_get($lookup->json(), 'data.0.id');
            if (! $lookup->successful()) {
                throw new RuntimeException('customer_lookup');
            }
            if (! $customerId) {
                $customer = $client->post('/customers', [
                    'name' => $organization->legal_name ?: $organization->name,
                    'cpfCnpj' => $document,
                    'email' => $organization->email,
                    'mobilePhone' => $phone['area'].$phone['number'],
                    'externalReference' => 'organization-'.$organization->id,
                    'notificationDisabled' => false,
                ]);
                $customerId = $customer->json('id');
                if (! $customer->successful() || ! $customerId) {
                    throw new RuntimeException('customer_create');
                }
            }

            $charge = $client->post('/payments', [
                'customer' => $customerId,
                'billingType' => 'PIX',
                'value' => round($invoice->amount / 100, 2),
                'dueDate' => $invoice->due_at->toDateString(),
                'description' => 'Assinatura FeliTalk - '.$subscription->plan->name,
                'externalReference' => $invoice->external_reference,
            ]);
            $paymentId = $charge->json('id');
            if (! $charge->successful() || ! $paymentId) {
                throw new RuntimeException('payment_create');
            }

            $pixResponse = $client->get('/payments/'.$paymentId.'/pixQrCode');
            $pix = $pixResponse->successful() ? $pixResponse->json('payload') : null;
            if (! $pix) {
                throw new RuntimeException('pix_qrcode');
            }

            $invoice->update([
                'status' => 'pending',
                'provider_payment_id' => $paymentId,
                'pix_copy_paste' => $pix,
                'provider_payload' => ['id' => $paymentId, 'invoice_url' => $charge->json('invoiceUrl')],
            ]);

            return $invoice->fresh();
        } catch (Throwable $exception) {
            report($exception);
            $invoice->update(['status' => 'failed', 'provider_payload' => ['error' => $exception->getMessage()]]);
            $this->alert($subscription, $invoice, 'Falha ao emitir a cobrança PIX da assinatura.');

            throw new RuntimeException('Falha ao gerar a cobrança pelo Asaas. A fatura pode ser reprocessada com segurança.');
        }
    }

    private function markInvoicePaid(SubscriptionInvoice $invoice, array $payload, ?string $chargeId): void
    {
        DB::transaction(function () use ($invoice, $payload, $chargeId) {
            $lockedInvoice = SubscriptionInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($lockedInvoice->status === 'paid') {
                return;
            }
            $lockedInvoice->update([
                'status' => 'paid',
                'paid_at' => now(),
                'provider_payload' => array_merge($lockedInvoice->provider_payload ?? [], ['paid' => true, 'charge_id' => $chargeId, 'event' => $payload['event'] ?? null]),
            ]);
            $subscription = OrganizationSubscription::query()->whereKey($lockedInvoice->organization_subscription_id)->lockForUpdate()->firstOrFail();
            $subscription->update([
                'status' => 'active',
                'current_period_start' => $lockedInvoice->period_start,
                'current_period_end' => $lockedInvoice->period_end,
                'grace_until' => null,
            ]);
            $this->applyPaidPlan($subscription->fresh(['organization', 'plan']));
        });
    }

    private function asaasRequest(PlatformBillingSetting $setting): PendingRequest
    {
        return Http::baseUrl(rtrim($setting->base_url, '/'))
            ->withHeaders(['access_token' => $setting->api_token, 'User-Agent' => 'FeliTalk/1.0'])
            ->acceptJson()->asJson()->connectTimeout(8)->timeout(30)->withoutRedirecting();
    }

    private function alert(OrganizationSubscription $subscription, SubscriptionInvoice $invoice, string $message): void
    {
        PlatformAlert::query()->create([
            'organization_id' => $subscription->organization_id,
            'severity' => 'warning',
            'type' => 'billing.invoice_failed',
            'title' => 'Falha na cobrança da assinatura',
            'message' => $message,
            'metadata' => ['invoice_id' => $invoice->id, 'invoice_number' => $invoice->number],
        ]);
    }

    /** @return array{country: string, area: string, number: string}|null */
    private function normalizePhone(string $value): ?array
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        if (strlen($digits) === 10 || strlen($digits) === 11) {
            $digits = '55'.$digits;
        }
        if (! in_array(strlen($digits), [12, 13], true) || ! str_starts_with($digits, '55')) {
            return null;
        }

        return ['country' => '55', 'area' => substr($digits, 2, 2), 'number' => substr($digits, 4)];
    }
}
