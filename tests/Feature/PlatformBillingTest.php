<?php

namespace Tests\Feature;

use App\Models\BillingPlan;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\PlatformBillingSetting;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class PlatformBillingTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_issues_pix_and_pagbank_webhook_activates_subscription_idempotently(): void
    {
        [$operator, $organization, $subscription] = $this->fixture();
        Http::fake([
            'https://sandbox.api.pagseguro.com/orders' => Http::response([
                'id' => 'ORDE_123456',
                'created_at' => now()->toIso8601String(),
                'qr_codes' => [['text' => '000201PIX-COPIA-E-COLA']],
            ], 201),
        ]);

        $this->actingAs($operator)
            ->post(route('platform.billing.invoices.issue', $subscription))
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('payment_link');

        $invoice = SubscriptionInvoice::query()->sole();
        $this->assertSame('pending', $invoice->status);
        $this->assertSame('000201PIX-COPIA-E-COLA', $invoice->pix_copy_paste);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://sandbox.api.pagseguro.com/orders'
            && $request->hasHeader('Authorization', 'Bearer sandbox-token-with-enough-characters')
            && $request->hasHeader('x-idempotency-key', $invoice->external_reference)
            && $request['reference_id'] === $invoice->external_reference
            && $request['items'][0]['unit_amount'] === 79900
            && $request['charges'][0]['payment_method']['type'] === 'PIX'
            && $request['customer']['phones'][0]['number'] === '999999999'
            && str_contains($request['notification_urls'][0], 'secret='));

        $paymentUrl = URL::temporarySignedRoute('billing.pay', now()->addHour(), ['invoice' => $invoice]);
        $this->get($paymentUrl)->assertOk()->assertSee('000201PIX-COPIA-E-COLA')->assertSee('R$ 799,00');

        $payload = [
            'id' => 'ORDE_123456',
            'reference_id' => $invoice->external_reference,
            'charges' => [['id' => 'CHAR_123456', 'status' => 'PAID']],
        ];
        $this->postJson(route('webhooks.platform-billing.pagbank', ['secret' => 'wrong-secret']), $payload)->assertForbidden();
        $this->postJson(route('webhooks.platform-billing.pagbank', ['secret' => str_repeat('w', 40)]), $payload)->assertOk();
        $paidAt = $invoice->fresh()->paid_at;
        $this->postJson(route('webhooks.platform-billing.pagbank', ['secret' => str_repeat('w', 40)]), $payload)->assertOk();

        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertTrue($paidAt->equalTo($invoice->fresh()->paid_at));
        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertSame('pro', $organization->fresh()->plan);
        $this->assertDatabaseHas('platform_audit_logs', [
            'actor_id' => $operator->id,
            'organization_id' => $organization->id,
            'action' => 'billing.invoice_issued',
        ]);
    }

    public function test_reissuing_same_period_reuses_pix_without_duplicate_provider_order(): void
    {
        [$operator, , $subscription] = $this->fixture();
        Http::fake(['*' => Http::response(['id' => 'ORDE_1', 'qr_codes' => [['text' => 'PIX-1']]], 201)]);

        $this->actingAs($operator)->post(route('platform.billing.invoices.issue', $subscription))->assertSessionHasNoErrors();
        $this->post(route('platform.billing.invoices.issue', $subscription))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('subscription_invoices', 1);
        Http::assertSentCount(1);
    }

    public function test_super_admin_can_charge_subscription_and_activate_it_with_asaas(): void
    {
        [$operator, $organization, $subscription] = $this->fixture();
        PlatformBillingSetting::query()->firstOrFail()->update([
            'provider' => 'asaas',
            'base_url' => 'https://api-sandbox.asaas.com/v3',
            'api_token' => 'sandbox-asaas-token-with-enough-characters',
            'webhook_secret' => str_repeat('a', 40),
        ]);
        Http::fake([
            'https://api-sandbox.asaas.com/v3/customers?*' => Http::response(['data' => []]),
            'https://api-sandbox.asaas.com/v3/customers' => Http::response(['id' => 'cus_asaas'], 200),
            'https://api-sandbox.asaas.com/v3/payments' => Http::response(['id' => 'pay_asaas', 'invoiceUrl' => 'https://sandbox.asaas.test/i/1'], 200),
            'https://api-sandbox.asaas.com/v3/payments/pay_asaas/pixQrCode' => Http::response(['payload' => 'PIX-ASAAS-123'], 200),
        ]);

        $this->actingAs($operator)->post(route('platform.billing.invoices.issue', $subscription))
            ->assertRedirect()->assertSessionHasNoErrors();

        $invoice = SubscriptionInvoice::query()->sole();
        $this->assertSame('asaas', $invoice->provider);
        $this->assertSame('PIX-ASAAS-123', $invoice->pix_copy_paste);
        $this->postJson(route('webhooks.platform-billing.asaas'), [
            'event' => 'PAYMENT_RECEIVED',
            'payment' => ['id' => 'pay_asaas', 'externalReference' => $invoice->external_reference],
        ], ['asaas-access-token' => str_repeat('a', 40)])->assertOk();

        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertSame('pro', $organization->fresh()->plan);
    }

    public function test_platform_asaas_webhook_registration_is_idempotent(): void
    {
        [$operator] = $this->fixture();
        PlatformBillingSetting::query()->firstOrFail()->update([
            'provider' => 'asaas',
            'base_url' => 'https://api-sandbox.asaas.com/v3',
            'api_token' => 'sandbox-asaas-token-with-enough-characters',
            'webhook_secret' => str_repeat('a', 40),
        ]);
        Http::fake([
            'https://api-sandbox.asaas.com/v3/webhooks' => Http::response(['data' => []]),
        ]);
        Http::fakeSequence('https://api-sandbox.asaas.com/v3/webhooks')
            ->push(['data' => []], 200)
            ->push(['id' => 'wh_asaas'], 200);

        $this->actingAs($operator)->post(route('platform.billing.webhook'))
            ->assertRedirect()->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://api-sandbox.asaas.com/v3/webhooks'
            && $request->hasHeader('access_token', 'sandbox-asaas-token-with-enough-characters')
            && $request['authToken'] === str_repeat('a', 40));
    }

    public function test_billing_configuration_is_restricted_to_platform_admin_and_keeps_secrets_encrypted(): void
    {
        [$operator, $organization] = $this->fixture();
        $tenantAdmin = User::factory()->create(['organization_id' => $organization->id, 'role' => 'admin', 'is_active' => true]);

        $this->actingAs($tenantAdmin)->get(route('platform.billing'))->assertForbidden();
        $this->actingAs($operator)->put(route('platform.billing.settings'), [
            'environment' => 'production',
            'base_url' => 'https://api.pagseguro.com',
            'api_token' => 'production-token-with-enough-characters',
            'webhook_secret' => str_repeat('z', 40),
            'is_active' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $setting = PlatformBillingSetting::query()->sole();
        $this->assertSame('production-token-with-enough-characters', $setting->api_token);
        $this->assertNotSame($setting->api_token, $setting->getRawOriginal('api_token'));
        $this->assertNotSame($setting->webhook_secret, $setting->getRawOriginal('webhook_secret'));
        $this->actingAs($operator)->get(route('platform.billing'))->assertOk()
            ->assertSee('Cobrança e assinaturas')
            ->assertDontSee('production-token-with-enough-characters')
            ->assertDontSee(str_repeat('z', 40));
    }

    public function test_renewal_command_expires_invoices_and_suspends_after_grace_period(): void
    {
        [, $organization, $subscription] = $this->fixture();
        $organization->update([
            'plan' => Organization::PLAN_PRO,
            'settings' => [
                'feature_overrides' => ['crm' => true, 'operational_flag' => false],
                'billing_feature_overrides' => ['crm'],
            ],
        ]);
        $subscription->update(['status' => 'past_due', 'auto_renew' => false, 'grace_until' => now()->subMinute()]);
        $subscription->invoices()->create([
            'number' => 'FT-EXPIRED-1',
            'status' => 'pending',
            'amount' => 79900,
            'period_start' => now()->subMonth(),
            'period_end' => now(),
            'due_at' => now()->subDay(),
            'external_reference' => 'saas-expired-1',
            'payment_token_hash' => hash('sha256', 'expired-1'),
        ]);

        $this->artisan('billing:renew')->assertSuccessful();

        $this->assertSame('expired', $subscription->invoices()->sole()->status);
        $this->assertSame('suspended', $subscription->fresh()->status);
        $this->assertSame(Organization::PLAN_ESSENTIAL, $organization->fresh()->plan);
        $this->assertArrayNotHasKey('crm', $organization->fresh()->settings['feature_overrides']);
        $this->assertFalse($organization->fresh()->settings['feature_overrides']['operational_flag']);
    }

    private function fixture(): array
    {
        $organization = Organization::query()->create([
            'name' => 'Escola Pagante',
            'legal_name' => 'Escola Pagante Ltda',
            'document' => '12.345.678/0001-95',
            'email' => 'financeiro@escola.test',
            'phone' => '(11) 99999-9999',
            'is_active' => true,
            'plan' => 'essential',
        ]);
        $operator = User::factory()->create(['organization_id' => null, 'is_active' => true]);
        $operator->forceFill(['is_platform_admin' => true])->save();
        PlatformBillingSetting::query()->create([
            'provider' => 'pagbank',
            'environment' => 'sandbox',
            'base_url' => 'https://sandbox.api.pagseguro.com',
            'api_token' => 'sandbox-token-with-enough-characters',
            'webhook_secret' => str_repeat('w', 40),
            'is_active' => true,
        ]);
        $plan = BillingPlan::query()->where('slug', 'pro')->firstOrFail();
        $subscription = OrganizationSubscription::query()->create([
            'organization_id' => $organization->id,
            'billing_plan_id' => $plan->id,
            'status' => 'pending',
            'auto_renew' => true,
        ]);

        return [$operator, $organization, $subscription];
    }
}
