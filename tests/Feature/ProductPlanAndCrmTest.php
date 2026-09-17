<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\CrmOpportunity;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductPlanAndCrmTest extends TestCase
{
    use RefreshDatabase;

    public function test_essential_plan_includes_core_crm_but_not_pro_or_addon_features(): void
    {
        $organization = $this->createOrganization(Organization::PLAN_ESSENTIAL);

        $this->assertTrue($organization->hasFeature('conversations'));
        $this->assertTrue($organization->hasFeature('crm'));
        $this->assertFalse($organization->hasFeature('context_search'));
        $this->assertFalse($organization->hasFeature('tickets'));
    }

    public function test_pro_plan_and_enabled_addons_are_resolved_independently(): void
    {
        $organization = $this->createOrganization(Organization::PLAN_PRO, ['tickets']);

        $this->assertTrue($organization->hasFeature('crm_forecast'));
        $this->assertTrue($organization->hasFeature('tickets'));
        $this->assertFalse($organization->hasFeature('events'));
    }

    public function test_resource_list_reflects_effective_overrides_without_plan_badges(): void
    {
        $organization = $this->createOrganization(Organization::PLAN_ESSENTIAL);
        $organization->update(['settings' => ['feature_overrides' => ['context_search' => true, 'crm' => false]]]);

        $resources = $organization->enabledFeatureLabels();
        $this->assertArrayHasKey('context_search', $resources);
        $this->assertArrayNotHasKey('crm', $resources);
    }

    public function test_resource_list_respects_capability_entitlements(): void
    {
        $organization = $this->createOrganization(Organization::PLAN_ESSENTIAL);
        $organization->update(['settings' => ['feature_entitlements' => ['felimeet' => true, 'payments' => false]]]);

        $this->assertArrayHasKey('felimeet', $organization->enabledFeatureLabels());
        $this->assertArrayNotHasKey('payments', $organization->enabledFeatureLabels());
    }

    public function test_admin_on_essential_plan_can_open_crm_pipeline(): void
    {
        $organization = $this->createOrganization(Organization::PLAN_ESSENTIAL);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get('/crm')
            ->assertOk()
            ->assertSee('CRM de oportunidades')
            ->assertDontSee('Plano Essencial');
    }

    public function test_admin_can_create_and_move_crm_opportunity(): void
    {
        $organization = $this->createOrganization(Organization::PLAN_ESSENTIAL);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);
        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Maria Responsavel',
            'phone' => '5511999999999',
            'contact_type' => 'prospect',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->post('/crm/opportunities', [
                'title' => 'Matricula 2027',
                'contact_id' => $contact->id,
                'stage' => 'new',
                'value' => '8.400,00',
                'next_action' => 'Agendar visita',
            ])
            ->assertRedirect('/crm');

        $opportunity = CrmOpportunity::query()->firstOrFail();
        $this->assertSame(840000, $opportunity->value);

        $this->actingAs($user)
            ->patch("/crm/opportunities/{$opportunity->id}/stage", ['stage' => 'proposal'])
            ->assertRedirect();

        $this->assertSame('proposal', $opportunity->fresh()->stage);
        $this->assertSame(75, $opportunity->fresh()->probability);
    }

    private function createOrganization(string $plan, array $addons = []): Organization
    {
        return Organization::query()->create([
            'name' => 'Escola Teste',
            'timezone' => 'America/Sao_Paulo',
            'plan' => $plan,
            'enabled_addons' => $addons,
            'is_active' => true,
        ]);
    }
}
