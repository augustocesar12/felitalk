<?php

namespace Tests\Feature;

use App\Models\ApiUsageLog;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerAreaTest extends TestCase
{
    use RefreshDatabase;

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
