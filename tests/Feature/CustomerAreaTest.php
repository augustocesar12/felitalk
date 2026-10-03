<?php

namespace Tests\Feature;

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
            ->assertSee('Prévia visual · dados demonstrativos')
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
            ->assertSee('Custos de IA')
            ->assertSee('Consumo de IA')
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
            ->assertSee('Custos de IA')
            ->assertSee('Custos Meta')
            ->assertSee('Classificação das mensagens')
            ->assertSee('data-meta-component="classification"', false)
            ->assertSee('Webhook Meta OK');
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
