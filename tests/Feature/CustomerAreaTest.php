<?php

namespace Tests\Feature;

use App\Contracts\StorageQuotaResolver;
use App\Models\ApiUsageLog;
use App\Models\BillingPlan;
use App\Models\Department;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\OrganizationSubscription;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Storage\StorageQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerAreaTest extends TestCase
{
    use RefreshDatabase;

    public function test_billing_is_visible_only_to_the_owning_tenant_and_only_after_issue(): void
    {
        [$organization, $admin] = $this->tenant();
        [$otherOrganization, $otherAdmin] = $this->tenant();
        $organization->update(['licensing_status' => 'legacy_local']);
        $otherOrganization->update(['licensing_status' => 'legacy_local']);
        $this->grant($organization, ['conversations' => true, 'attendance' => true]);
        $this->grant($otherOrganization, ['conversations' => true, 'attendance' => true]);
        $plan = BillingPlan::query()->firstOrFail();
        $ownSubscription = OrganizationSubscription::query()->create(['organization_id' => $organization->id, 'billing_plan_id' => $plan->id, 'status' => 'pending']);
        $otherSubscription = OrganizationSubscription::query()->create(['organization_id' => $otherOrganization->id, 'billing_plan_id' => $plan->id, 'status' => 'pending']);
        $otherInvoice = $this->invoice($otherSubscription, 'OTHER-001');

        $this->actingAs($admin)->get(route('customer-area.index'))
            ->assertOk()->assertSee('Nenhuma cobrança gerada até o momento.')
            ->assertDontSee($otherInvoice->number);

        $invoice = $this->invoice($ownSubscription, 'OWN-001');
        $this->actingAs($admin)->get(route('customer-area.index'))
            ->assertOk()->assertSee('1 cobrança disponível')
            ->assertSee($invoice->number)->assertDontSee($otherInvoice->number);
        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()->assertSee('1 cobrança disponível');
        $this->actingAs($admin)->get(route('conversations.index'))
            ->assertOk()->assertSee('sidebar-customer-area-link', false)
            ->assertSee('data-billing-count="1"', false);
        $this->actingAs($otherAdmin)->get(route('customer-area.index'))
            ->assertOk()->assertSee($otherInvoice->number)->assertDontSee($invoice->number);
    }

    public function test_erpro_billing_snapshot_is_visible_only_to_its_organization(): void
    {
        [$organization, $admin] = $this->tenant();
        [$otherOrganization, $otherAdmin] = $this->tenant();
        $this->grant($organization, ['conversations' => true]);
        $this->grant($otherOrganization, ['conversations' => true]);

        $license = $organization->license;
        $snapshot = $license->snapshot;
        $snapshot['billing'] = [
            'charges' => [[
                'id' => 42, 'description' => 'Licenca FeliTalk - Pro - 11/2026',
                'status' => 'PENDING', 'amount_cents' => 12990,
                'due_date' => '2026-11-25', 'payment_url' => 'https://www.asaas.com/i/example',
            ]],
            'pending_count' => 1, 'synced_at' => now()->toIso8601String(),
        ];
        $license->update(['snapshot' => $snapshot]);

        $this->actingAs($admin)->get(route('customer-area.index'))
            ->assertOk()->assertSee('ERPRO-42')->assertSee('R$ 129,90')
            ->assertSee('https://www.asaas.com/i/example')
            ->assertSee('1 cobrança disponível')->assertDontSee('Agendamentos');
        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()->assertSee('1 cobrança disponível');
        $this->actingAs($admin)->get(route('conversations.index'))
            ->assertOk()->assertSee('conversation-index-workspace', false)
            ->assertSee('sidebar-customer-area-link', false)
            ->assertSee('data-billing-count="1"', false);
        $this->actingAs($otherAdmin)->get(route('conversations.index'))
            ->assertOk()->assertSee('sidebar-customer-area-link', false)
            ->assertDontSee('data-billing-count=', false);
        $attendant = User::factory()->create([
            'organization_id' => $organization->id, 'role' => User::ROLE_ATTENDANT, 'is_active' => true,
        ]);
        $this->actingAs($attendant)->get(route('conversations.index'))
            ->assertOk()->assertDontSee('sidebar-customer-area-link', false)
            ->assertDontSee('data-billing-count=', false);
        $this->actingAs($otherAdmin)->get(route('customer-area.index'))
            ->assertOk()->assertDontSee('ERPRO-42')
            ->assertSee('Cobranças ainda não sincronizadas com o ERPRO.');

        $snapshot['billing']['pending_count'] = 0;
        $license->update(['snapshot' => $snapshot]);
        $admin->unsetRelation('organization');
        $this->actingAs($admin)->get(route('conversations.index'))
            ->assertOk()->assertDontSee('data-billing-count=', false);
    }

    private function invoice(OrganizationSubscription $subscription, string $number): SubscriptionInvoice
    {
        return $subscription->invoices()->create([
            'number' => $number, 'status' => 'pending', 'amount' => 10000, 'currency' => 'BRL',
            'period_start' => now()->startOfMonth(), 'period_end' => now()->endOfMonth(),
            'due_at' => now()->addDays(5), 'provider' => 'asaas',
            'external_reference' => $number, 'payment_token_hash' => hash('sha256', $number),
        ]);
    }

    public function test_admin_can_open_customer_area_from_sidebar_without_replacing_dashboard(): void
    {
        [$organization, $admin] = $this->tenant();
        $this->grant($organization, ['conversations' => true, 'whatsapp_meta' => false]);

        $this->actingAs($admin)->get('/customer-area')
            ->assertOk()
            ->assertViewIs('customer-area.index')
            ->assertSee('Área do Cliente')
            ->assertSee('Dados locais do FeliTalk')
            ->assertSee('Não sincronizado')
            ->assertDontSee('FeliTalk Professional')
            ->assertSee('href="'.route('customer-area.index').'"', false);

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Visão administrativa')
            ->assertSee('Dashboard');
    }

    public function test_customer_area_requires_authenticated_organization_admin(): void
    {
        $this->get(route('customer-area.index'))->assertRedirect(route('login'));

        [$organization] = $this->tenant();
        $attendant = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
            'is_active' => true,
        ]);

        $this->actingAs($attendant)->get(route('customer-area.index'))->assertForbidden();
    }

    public function test_meta_components_are_hidden_without_meta_entitlement(): void
    {
        [$organization, $admin] = $this->tenant();
        $this->grant($organization, ['conversations' => true, 'whatsapp_meta' => false]);

        $this->actingAs($admin)->get(route('customer-area.index'))
            ->assertOk()
            ->assertSee('Custo estimado de IA')
            ->assertDontSee('Custos Meta')
            ->assertDontSee('Classificação das mensagens')
            ->assertDontSee('data-meta-component=', false);
    }

    public function test_meta_components_are_visible_with_existing_meta_entitlement_alias(): void
    {
        [$organization, $admin] = $this->tenant();
        $this->grant($organization, ['conversations' => true, 'whatsapp-meta' => true]);

        $this->actingAs($admin)->get(route('customer-area.index', ['period' => '90d']))
            ->assertOk()
            ->assertViewHas('selectedPeriod', '90d')
            ->assertSee('Custo estimado de IA')
            ->assertSee('Custos Meta')
            ->assertSee('Classificação das mensagens')
            ->assertSee('data-meta-component="classification"', false)
            ->assertSee('Dados da Meta ainda não disponíveis')
            ->assertDontSee('Webhook Meta OK')
            ->assertDontSee('Plano ativo')
            ->assertDontSee('R$ 326,80');
    }

    public function test_selected_period_drives_real_ai_usage_without_commercial_values(): void
    {
        [$organization, $admin] = $this->tenant();
        $this->grant($organization, ['conversations' => true, 'whatsapp_meta' => false]);
        ApiUsageLog::query()->create([
            'organization_id' => $organization->id,
            'provider' => 'openai',
            'feature' => 'ai_summary',
            'model' => 'test-model',
            'input_tokens' => 10,
            'output_tokens' => 5,
            'total_tokens' => 15,
            'estimated_cost_usd' => 0.25,
            'currency' => 'USD',
        ]);
        $oldUsage = ApiUsageLog::query()->create([
            'organization_id' => $organization->id,
            'provider' => 'openai',
            'feature' => 'ai_intent',
            'model' => 'test-model',
            'estimated_cost_usd' => 2,
            'currency' => 'USD',
        ]);
        $oldUsage->forceFill(['created_at' => now()->subDays(20), 'updated_at' => now()->subDays(20)])->saveQuietly();

        $this->actingAs($admin)->get(route('customer-area.index', ['period' => '7d']))
            ->assertOk()
            ->assertViewHas('aiUsage', fn (array $usage) => $usage['calls'] === 1 && $usage['total_tokens'] === 15)
            ->assertSee('USD 0,250000')
            ->assertSee('1 chamadas no período')
            ->assertDontSee('USD 2,250000');
    }

    public function test_customer_area_combines_real_tenant_usage_with_v2_effective_limits_and_plan(): void
    {
        [$organization, $admin] = $this->tenant();
        User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ATTENDANT, 'is_active' => true]);
        Department::query()->create(['organization_id' => $organization->id, 'name' => 'Comercial', 'slug' => 'comercial', 'is_active' => true]);
        WhatsappInstance::query()->create([
            'organization_id' => $organization->id, 'name' => 'Meta', 'provider' => 'whatsapp_cloud_api',
            'instance_key' => 'meta-'.$organization->id, 'base_url' => 'https://graph.facebook.com',
            'api_key' => 'test-secret', 'status' => 'connected', 'is_active' => true,
        ]);
        app()->bind(StorageQuotaResolver::class, fn () => new class implements StorageQuotaResolver
        {
            public function quotaBytes(Organization $organization): int
            {
                return 100 * 1_073_741_824;
            }
        });
        app(StorageQuotaService::class)->reconcile($organization->id, 12 * 1_073_741_824);
        OrganizationLicense::query()->create([
            'organization_id' => $organization->id,
            'erpro_tenant_id' => $organization->licensing_external_id,
            'credentials' => [],
            'status' => 'active',
            'snapshot' => [
                'schema_version' => 2, 'valid' => true, 'status' => 'active',
                'plan' => ['slug' => 'professional', 'name' => 'FeliTalk Professional', 'status' => 'active'],
                'entitlements' => ['whatsapp-meta' => true],
                'limits' => ['max_users' => 999],
                'commercial_contract' => [
                    'entitlements' => ['whatsapp_meta' => true],
                    'limits' => [
                        'agents' => ['unit' => 'users', 'effective' => 10, 'unlimited' => false],
                        'departments' => ['unit' => 'departments', 'effective' => 6, 'unlimited' => false],
                        'channels' => ['unit' => 'channels', 'effective' => 2, 'unlimited' => false],
                        'storage' => ['unit' => 'bytes', 'effective' => 20 * 1_073_741_824, 'unlimited' => false],
                    ],
                ],
            ],
            'checked_at' => now(), 'last_check_attempt_at' => now(), 'last_validated_at' => now(),
            'valid_until' => now()->addHour(),
        ]);

        $this->actingAs($admin)->get(route('customer-area.index'))
            ->assertOk()
            ->assertViewHas('commercial', fn (array $commercial) => data_get($commercial, 'limits.agents.used') === 2
                && data_get($commercial, 'limits.agents.limit') === 10
                && data_get($commercial, 'limits.departments.used') === 1
                && data_get($commercial, 'limits.channels.limit') === 2
                && data_get($commercial, 'limits.storage.used') === 12 * 1_073_741_824
                && data_get($commercial, 'limits.storage.limit') === 20 * 1_073_741_824)
            ->assertSee('FeliTalk Professional')
            ->assertSee('Plano ativo')
            ->assertSee('12,00 GB')
            ->assertSee('20,00 GB')
            ->assertSee('Custos Meta')
            ->assertDontSee('Limite contratual ainda não sincronizado');
    }

    public function test_customer_area_represents_unlimited_and_stale_without_a_percentage(): void
    {
        [$organization, $admin] = $this->tenant();
        OrganizationLicense::query()->create([
            'organization_id' => $organization->id,
            'erpro_tenant_id' => $organization->licensing_external_id,
            'credentials' => [],
            'status' => 'active',
            'snapshot' => [
                'schema_version' => 2, 'valid' => true,
                'plan' => ['slug' => 'unlimited', 'name' => 'Plano Ilimitado', 'status' => 'active'],
                'commercial_contract' => [
                    'entitlements' => ['whatsapp_meta' => false],
                    'limits' => ['agents' => ['unit' => 'users', 'effective' => null, 'unlimited' => true]],
                ],
            ],
            'checked_at' => now(), 'last_check_attempt_at' => now(),
            'last_validated_at' => now()->subMinutes(5), 'last_failed_at' => now(),
            'last_error' => 'temporary outage', 'valid_until' => now()->addHour(),
        ]);

        $this->actingAs($admin)->get(route('customer-area.index'))
            ->assertOk()
            ->assertSee('Plano Ilimitado')
            ->assertSee('Ilimitado')
            ->assertSee('Dados comerciais podem estar desatualizados.')
            ->assertDontSee('Custos Meta');
    }

    /** @return array{Organization, User} */
    private function tenant(): array
    {
        $organization = Organization::query()->create([
            'name' => 'Tenant '.Str::random(5),
            'document' => '12.345.678/0001-90',
            'email' => 'tenant-'.Str::random(5).'@example.test',
            'timezone' => 'America/Sao_Paulo',
            'plan' => Organization::PLAN_ESSENTIAL,
            'is_active' => true,
            'licensing_external_id' => (string) Str::uuid(),
            'licensing_status' => 'licensed',
        ]);
        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        return [$organization, $admin];
    }

    private function grant(Organization $organization, array $entitlements): void
    {
        OrganizationLicense::query()->create([
            'organization_id' => $organization->id,
            'credentials' => ['client_id' => 'test', 'client_secret' => 'test-secret'],
            'erpro_tenant_id' => $organization->licensing_external_id,
            'snapshot' => [
                'valid' => true,
                'status' => 'licensed',
                'entitlements' => $entitlements,
                'modules' => array_keys(array_filter($entitlements)),
            ],
            'checked_at' => now(),
            'last_check_attempt_at' => now(),
            'last_validated_at' => now(),
            'valid_until' => now()->addHour(),
        ]);
        $organization->unsetRelation('license');
    }
}
