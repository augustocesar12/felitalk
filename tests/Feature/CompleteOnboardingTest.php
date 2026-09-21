<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\OnboardingEvent;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\OrganizationOnboarding;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Onboarding\OnboardingManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class CompleteOnboardingTest extends TestCase
{
    use RefreshDatabase;

    public function test_pending_suspended_and_revoked_organizations_see_a_persistent_blocked_state(): void
    {
        foreach (['pending_activation', 'suspended', 'revoked'] as $status) {
            [$organization, $admin] = $this->tenant($status);
            $this->actingAs($admin)->get(route('onboarding.show'))->assertOk()->assertSee('Aguardando liberação no ERPRO');
            $this->actingAs($admin)->post(route('onboarding.start'))->assertSessionHas('success');
            $this->assertSame('blocked', OrganizationOnboarding::where('organization_id', $organization->id)->firstOrFail()->status);
        }
    }

    public function test_licensed_admin_can_start_and_resume_from_backend_state(): void
    {
        [$organization, $admin] = $this->tenant('licensed');
        $this->grant($organization, ['whatsapp_meta' => true]);

        $this->actingAs($admin)->post(route('onboarding.start'))->assertSessionHas('success');
        $this->actingAs($admin)->post(route('onboarding.steps.complete', 'organization'))->assertSessionHas('success');

        $state = OrganizationOnboarding::where('organization_id', $organization->id)->firstOrFail();
        $this->assertSame('channel', $state->current_step);
        $this->actingAs($admin)->get(route('onboarding.show'))->assertOk()->assertSee('Conecte o WhatsApp');
        $this->assertDatabaseHas('onboarding_events', ['organization_id' => $organization->id, 'type' => 'onboarding.started']);
    }

    public function test_non_manager_cannot_access_onboarding(): void
    {
        [$organization] = $this->tenant('licensed');
        $attendant = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ATTENDANT, 'is_active' => true]);
        $this->actingAs($attendant)->get(route('onboarding.show'))->assertForbidden();
    }

    public function test_provider_entitlements_are_authoritative_for_licensed_tenant(): void
    {
        [$organization] = $this->tenant('licensed');
        $this->grant($organization, ['whatsapp_meta' => true, 'evolution' => false]);
        $manager = app(OnboardingManager::class);
        $this->assertTrue($manager->providerAllowed($organization, 'whatsapp_meta'));
        $this->assertFalse($manager->providerAllowed($organization, 'evolution'));
        $this->expectException(RuntimeException::class);
        $manager->assertProviderAllowed($organization, 'evolution');
    }

    public function test_final_diagnostic_completes_idempotently_without_cross_tenant_resources(): void
    {
        [$organization, $admin] = $this->tenant('licensed');
        $this->grant($organization, ['whatsapp_meta' => true]);
        Department::query()->create(['organization_id' => $organization->id, 'name' => 'Atendimento', 'slug' => 'atendimento', 'is_active' => true]);
        WhatsappInstance::query()->create([
            'organization_id' => $organization->id, 'name' => 'Meta', 'provider' => 'whatsapp_cloud_api',
            'instance_key' => 'meta-test', 'base_url' => 'https://graph.facebook.com', 'api_key' => '', 'status' => 'connected',
            'is_active' => true, 'settings' => ['cloud_api_phone_number_id' => '123', 'cloud_api_webhook_url' => 'https://example.test/webhook'],
        ]);
        $manager = app(OnboardingManager::class);
        $manager->start($organization, $admin);
        $first = $manager->complete($organization, $admin);
        $second = $manager->complete($organization, $admin);
        $this->assertSame('completed', $second->status);
        $this->assertNotNull($first->completed_at);
        $this->assertSame(1, OnboardingEvent::where('organization_id', $organization->id)->where('type', 'onboarding.completed')->count());
    }

    public function test_legacy_tenant_is_not_forced_through_new_onboarding(): void
    {
        [$organization] = $this->tenant('legacy_local');
        $this->assertSame('completed', app(OnboardingManager::class)->state($organization)->status);
    }

    private function tenant(string $status): array
    {
        $organization = Organization::query()->create([
            'name' => 'Tenant '.Str::random(5), 'plan' => Organization::PLAN_ESSENTIAL, 'is_active' => true,
            'licensing_external_id' => (string) Str::uuid(), 'licensing_status' => $status,
        ]);
        $admin = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        return [$organization, $admin];
    }

    private function grant(Organization $organization, array $entitlements): void
    {
        OrganizationLicense::query()->create([
            'organization_id' => $organization->id,
            'credentials' => ['client_id' => 'test', 'client_secret' => 'test-secret'],
            'erpro_tenant_id' => $organization->licensing_external_id,
            'snapshot' => ['valid' => true, 'status' => 'licensed', 'entitlements' => $entitlements, 'modules' => array_keys(array_filter($entitlements))],
            'checked_at' => now(), 'last_check_attempt_at' => now(), 'last_validated_at' => now(), 'valid_until' => now()->addHour(),
        ]);
        $organization->unsetRelation('license');
    }
}
