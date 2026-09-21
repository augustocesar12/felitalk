<?php

namespace Tests\Feature;

use App\Jobs\ProcessAsaasWebhook;
use App\Models\Conversation;
use App\Models\ConversationPayment;
use App\Models\Department;
use App\Models\Organization;
use App\Models\OrganizationDomain;
use App\Models\User;
use App\Services\Payments\AsaasService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PaymentSecurityAndAsaasTest extends TestCase
{
    use RefreshDatabase;

    public function test_laragon_test_domain_is_allowed_only_as_a_local_development_host(): void
    {
        $this->call('GET', 'http://etec-pro.test/login', [], [], [], [
            'HTTP_HOST' => 'etec-pro.test',
            'SERVER_NAME' => 'etec-pro.test',
        ])->assertOk();

        config()->set('app.env', 'production');
        $this->call('GET', 'https://unknown-project.test/login', [], [], [], [
            'HTTP_HOST' => 'unknown-project.test',
            'SERVER_NAME' => 'unknown-project.test',
        ])->assertBadRequest();
    }

    public function test_asaas_adapter_creates_neutral_checkout_for_enabled_payment_methods(): void
    {
        [, $department, $conversation] = $this->paymentFixture();
        Http::fake([
            'https://api-sandbox.asaas.com/v3/customers?*' => Http::response(['data' => []]),
            'https://api-sandbox.asaas.com/v3/customers' => Http::response(['id' => 'cus_123'], 200),
            'https://api-sandbox.asaas.com/v3/payments' => Http::response([
                'id' => 'pay_123',
                'customer' => 'cus_123',
                'billingType' => 'UNDEFINED',
                'invoiceUrl' => 'https://sandbox.asaas.com/i/pay_123',
                'dueDate' => now()->addDay()->toDateString(),
            ], 200),
        ]);

        $response = app(AsaasService::class)->createCharge(
            $department,
            $conversation,
            ['name' => 'Cliente', 'email' => 'cliente@example.test', 'tax_id' => '52998224725', 'cellphone' => '5511999999999'],
            25990,
            'Inscrição',
            'conv-1-payment-1'
        );

        $this->assertSame('pay_123', $response['id']);
        $this->assertSame('undefined', $response['local_payment_method']);
        $this->assertSame('https://sandbox.asaas.com/i/pay_123', $response['invoiceUrl']);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api-sandbox.asaas.com/v3/payments'
            && $request->hasHeader('access_token', 'asaas-sandbox-key')
            && $request['billingType'] === 'UNDEFINED'
            && $request['value'] === 259.9);
    }

    public function test_asaas_webhook_requires_secret_and_only_received_event_settles_payment(): void
    {
        [, $department, $conversation] = $this->paymentFixture();
        $payment = ConversationPayment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $department->id,
            'provider' => 'asaas',
            'provider_payment_id' => 'pay_123',
            'external_reference' => 'conv-1-payment-1',
            'amount' => 25990,
            'status' => 'pending',
        ]);
        Queue::fake();

        $payload = ['event' => 'PAYMENT_CONFIRMED', 'payment' => ['id' => 'pay_123', 'externalReference' => 'conv-1-payment-1']];
        $this->postJson(route('webhooks.asaas'), $payload, ['asaas-access-token' => 'wrong'])->assertForbidden();
        $this->postJson(route('webhooks.asaas'), $payload, ['asaas-access-token' => str_repeat('s', 40)])->assertAccepted();
        $payload['event'] = 'PAYMENT_RECEIVED';
        $this->postJson(route('webhooks.asaas'), $payload, ['asaas-access-token' => str_repeat('s', 40)])->assertAccepted();
        Queue::assertPushed(ProcessAsaasWebhook::class, 2);
    }

    public function test_asaas_webhook_can_be_registered_without_exposing_provider_to_payer(): void
    {
        [, $department] = $this->paymentFixture();
        Http::fake([
            'https://api-sandbox.asaas.com/v3/webhooks' => Http::sequence()
                ->push(['data' => []], 200)
                ->push(['id' => 'wbh_123'], 200),
        ]);

        $result = app(AsaasService::class)->configureWebhook($department);

        $this->assertSame('wbh_123', $result['id']);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://api-sandbox.asaas.com/v3/webhooks'
            && $request['authToken'] === str_repeat('s', 40)
            && in_array('PAYMENT_RECEIVED', $request['events'], true));
    }

    public function test_login_is_temporarily_blocked_after_repeated_failures(): void
    {
        $user = User::factory()->create(['email' => 'locked@example.test', 'is_active' => true]);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-password'])->assertSessionHasErrors('email');
        }

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_verified_domain_prevents_cross_company_login_and_adds_security_headers(): void
    {
        $domainOrganization = Organization::query()->create(['name' => 'Empresa do domínio', 'is_active' => true]);
        $otherOrganization = Organization::query()->create(['name' => 'Outra empresa', 'is_active' => true]);
        OrganizationDomain::query()->create([
            'organization_id' => $domainOrganization->id,
            'domain' => 'portal.cliente.test',
            'verification_token' => str_repeat('v', 48),
            'status' => 'active',
            'ssl_status' => 'active',
            'verified_at' => now(),
        ]);
        $otherUser = User::factory()->create(['organization_id' => $otherOrganization->id, 'email' => 'other@example.test', 'is_active' => true]);

        $this->call('POST', 'https://portal.cliente.test/login', ['email' => $otherUser->email, 'password' => 'password'], [], [], [
            'HTTP_HOST' => 'portal.cliente.test',
            'SERVER_NAME' => 'portal.cliente.test',
        ])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->call('GET', 'https://portal.cliente.test/register', [], [], [], ['HTTP_HOST' => 'portal.cliente.test'])
            ->assertNotFound();
        $this->call('GET', 'https://portal.cliente.test/login', [], [], [], ['HTTP_HOST' => 'portal.cliente.test', 'SERVER_NAME' => 'portal.cliente.test'])
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_pending_domain_is_not_accepted_as_a_tenant_host(): void
    {
        $organization = Organization::query()->create(['name' => 'Empresa pendente', 'is_active' => true]);
        OrganizationDomain::query()->create([
            'organization_id' => $organization->id, 'domain' => 'pendente.example.com',
            'verification_token' => str_repeat('p', 48), 'status' => 'pending_verification', 'ssl_status' => 'pending',
        ]);
        config()->set('app.env', 'production');
        $this->call('GET', 'https://pendente.example.com/login', [], [], [], [
            'HTTP_HOST' => 'pendente.example.com', 'SERVER_NAME' => 'pendente.example.com',
        ])->assertBadRequest();
    }

    public function test_active_custom_domain_cannot_receive_control_plane_endpoint(): void
    {
        $organization = Organization::query()->create(['name' => 'Empresa ativa', 'is_active' => true]);
        OrganizationDomain::query()->create([
            'organization_id' => $organization->id, 'domain' => 'cliente.example.com',
            'verification_token' => str_repeat('a', 48), 'status' => 'active', 'ssl_status' => 'active', 'verified_at' => now(),
        ]);
        $this->call('POST', 'https://cliente.example.com/api/platform/v1/provision', [], [], [], [
            'HTTP_HOST' => 'cliente.example.com', 'SERVER_NAME' => 'cliente.example.com', 'CONTENT_TYPE' => 'application/json',
        ], '{}')->assertBadRequest();
    }

    private function paymentFixture(): array
    {
        $organization = Organization::query()->create(['name' => 'Escola', 'email' => 'financeiro@escola.test', 'is_active' => true]);
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Financeiro',
            'slug' => 'financeiro',
            'is_active' => true,
            'payment_enabled' => true,
            'payment_provider' => 'asaas',
            'payment_settings' => [
                'environment' => 'sandbox',
                'base_url' => 'https://api-sandbox.asaas.com/v3',
                'pix_enabled' => true,
                'credit_card_enabled' => true,
                'boleto_enabled' => true,
                'expires_in' => 3600,
            ],
            'payment_credentials' => ['api_key' => 'asaas-sandbox-key', 'webhook_secret' => str_repeat('s', 40)],
        ]);
        $conversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'current_department_id' => $department->id,
            'department_id' => $department->id,
            'contact_name' => 'Cliente',
            'contact_phone' => '5511999999999',
            'status' => 'open',
        ]);

        return [$organization, $department, $conversation];
    }
}
