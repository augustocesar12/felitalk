<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\MetaEmbeddedSignupSetting;
use App\Models\OnboardingEvent;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\OrganizationOnboarding;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Onboarding\OnboardingManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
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

    public function test_normal_whatsapp_screen_hides_unlicensed_provider(): void
    {
        [$organization, $admin] = $this->tenant('licensed');
        $this->grant($organization, ['whatsapp_meta' => true, 'evolution' => false]);
        $this->actingAs($admin)->get(route('settings.whatsapp-instances.index'))
            ->assertOk()
            ->assertSee('Conectar com a Meta')
            ->assertDontSee('Adicionar canal por QR Code');
    }

    public function test_licensed_tenant_with_evolution_instance_can_see_both_provider_options(): void
    {
        config(['event_engine.module_map' => []]); // Simulate an older production config cache.
        [$organization, $admin] = $this->tenant('licensed');
        $this->grant($organization, [
            'conversations' => true,
            'evolution' => true,
            'whatsapp-meta' => true,
        ]);
        WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Evolution',
            'provider' => 'evolution_go',
            'instance_key' => 'evolution-test',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'test-key',
            'status' => 'connected',
            'is_active' => true,
        ]);

        $this->actingAs($admin)->get(route('settings.whatsapp-instances.index'))
            ->assertOk()
            ->assertSee('Conectar com a Meta')
            ->assertSee('Adicionar canal por QR Code')
            ->assertSee('data-connection-intent="add"', false);

        $this->actingAs($admin)->post(route('onboarding.start'))->assertSessionHas('success');
        $this->actingAs($admin)->post(route('onboarding.steps.complete', 'organization'))->assertSessionHas('success');
        $this->actingAs($admin)->get(route('onboarding.show'))
            ->assertOk()
            ->assertSee('Conectar com a Meta')
            ->assertSee('Adicionar canal por QR Code')
            ->assertSee('data-connection-intent="add"', false);
    }

    public function test_admin_dashboard_shows_tenant_scoped_channel_indicators_and_meta_readiness(): void
    {
        [$organization, $admin] = $this->tenant('licensed');
        $this->grant($organization, ['conversations' => true, 'evolution' => true, 'whatsapp-meta' => true]);
        $other = $this->tenant('licensed')[0];

        foreach ([$organization, $other] as $tenant) {
            WhatsappInstance::query()->create([
                'organization_id' => $tenant->id,
                'name' => 'Evolution',
                'provider' => 'evolution_go',
                'instance_key' => 'evolution-'.$tenant->id,
                'base_url' => 'https://evolution.example.test',
                'api_key' => 'test-key',
                'status' => 'connected',
                'is_active' => true,
            ]);
        }

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertViewHas('activeChannels', 1)
            ->assertViewHas('metaAllowed', true)
            ->assertViewHas('metaReady', false)
            ->assertSee('Configuração pendente');

        MetaEmbeddedSignupSetting::query()->create([
            'app_id' => '123456',
            'app_secret' => 'test-secret',
            'configuration_id' => '123456789',
            'verify_token' => 'test-verify-token',
            'is_active' => true,
        ]);

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertViewHas('activeChannels', 1)
            ->assertViewHas('metaReady', true)
            ->assertSee('Meta / Cloud API')
            ->assertSee('Disponível')
            ->assertDontSee('test-secret')
            ->assertDontSee('test-verify-token');
    }

    public function test_empty_conversation_screen_only_links_to_licensed_providers(): void
    {
        [$organization, $admin] = $this->tenant('licensed');
        $this->grant($organization, [
            'conversations' => true,
            'evolution' => true,
            'whatsapp-meta' => false,
        ]);

        $this->actingAs($admin)->get(route('conversations.index'))
            ->assertOk()
            ->assertDontSee('Conectar com a Meta')
            ->assertSee('Conectar por QR');

        $this->actingAs($admin)->get(route('settings.whatsapp-instances.index'))
            ->assertOk()
            ->assertDontSee('Conectar com a Meta')
            ->assertSee('Meta/Cloud API não está liberada')
            ->assertSee('Adicionar canal por QR Code');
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
        OrganizationOnboarding::where('organization_id', $organization->id)->firstOrFail()->update([
            'metadata' => ['operations_saved_at' => now()->toIso8601String()],
        ]);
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

    public function test_inline_setup_updates_existing_models_and_keeps_tenant_scope(): void
    {
        Mail::fake();
        [$organization, $admin] = $this->tenant('licensed');
        $other = Organization::query()->create(['name' => 'Outro tenant', 'is_active' => true]);
        $foreignDepartment = Department::query()->create(['organization_id' => $other->id, 'name' => 'Privado', 'slug' => 'privado', 'is_active' => true]);

        $this->actingAs($admin)->put(route('onboarding.organization.update'), [
            'name' => 'Tenant configurado', 'legal_name' => 'Tenant Configurado Ltda.', 'document' => '11.111.111/0001-11',
            'email' => 'contato@configurado.test', 'phone' => '(11) 99999-0000', 'timezone' => 'America/Sao_Paulo',
        ])->assertSessionHas('success');
        $this->actingAs($admin)->post(route('onboarding.departments.store'), [
            'name' => 'Comercial', 'description' => 'Vendas', 'is_active' => 1, 'is_public_entry' => 1,
        ])->assertSessionHas('success');
        $department = $organization->departments()->where('slug', 'comercial')->firstOrFail();
        $this->actingAs($admin)->post(route('onboarding.team.store'), [
            'name' => 'Atendente', 'email' => 'atendente@configurado.test', 'role' => User::ROLE_ATTENDANT,
            'department_ids' => [$department->id, $foreignDepartment->id],
        ])->assertSessionHas('success');
        $member = User::query()->where('email', 'atendente@configurado.test')->firstOrFail();
        $this->assertSame([$department->id], $member->departments()->pluck('departments.id')->all());
        $this->actingAs($admin)->put(route('onboarding.operations.update'), [
            'department_id' => $department->id, 'initial_message' => 'Olá, como podemos ajudar?',
            'is_public_entry' => 1, 'show_attendant_name_on_messages' => 1,
        ])->assertSessionHas('success');
        $this->assertSame('Olá, como podemos ajudar?', $department->fresh()->initial_message);
        $this->assertNotNull(data_get($organization->onboarding()->first()->metadata, 'operations_saved_at'));

        $this->actingAs($admin)->put(route('onboarding.departments.update', $foreignDepartment), [
            'name' => 'Tentativa indevida', 'is_active' => 1,
        ])->assertSessionHas('error');
        $this->assertSame('Privado', $foreignDepartment->fresh()->name);
    }

    private function tenant(string $status): array
    {
        $organization = Organization::query()->create([
            'name' => 'Tenant '.Str::random(5), 'document' => '12.345.678/0001-90',
            'email' => 'tenant-'.Str::random(5).'@example.test', 'timezone' => 'America/Sao_Paulo',
            'plan' => Organization::PLAN_ESSENTIAL, 'is_active' => true,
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
