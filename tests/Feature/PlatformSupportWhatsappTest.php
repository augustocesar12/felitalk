<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\PlatformAccessSession;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PlatformSupportWhatsappTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.evolution_go.base_url', 'http://evolution.test');
        config()->set('services.evolution_go.global_api_key', 'fake-global');
        Http::preventStrayRequests();
    }

    public function test_configuration_support_can_reconnect_and_poll_with_actor_and_target_audit(): void
    {
        [$operator, $target, $channel] = $this->access();
        $this->fakeProvider();
        $this->postJson(route('onboarding.whatsapp.connect'), [
            'mode' => 'qr', 'intent' => 'reconnect', 'instance_id' => $channel->id,
        ])->assertOk()->assertJsonPath('instance_id', $channel->id)->assertJsonPath('status', 'awaiting_pairing');
        $this->getJson(route('onboarding.whatsapp.status', ['instance_id' => $channel->id]))
            ->assertOk()->assertJsonPath('connected', false);
        foreach (['onboarding.whatsapp.connect', 'onboarding.whatsapp.status'] as $route) {
            $this->assertDatabaseHas('platform_audit_logs', [
                'actor_id' => $operator->id, 'target_user_id' => $target->id,
                'organization_id' => $target->organization_id, 'action' => 'support.request',
                'route' => $route, 'http_status' => 200,
            ]);
        }
        $this->assertAuthenticatedAs($operator);
        $this->assertDatabaseCount('whatsapp_instances', 1);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/send/'));
    }

    public function test_configuration_support_can_add_a_named_channel_without_reusing_another(): void
    {
        [$operator, $target, $old] = $this->access();
        $this->fakeProvider();
        $response = $this->postJson(route('onboarding.whatsapp.connect'), [
            'mode' => 'qr', 'intent' => 'add', 'attempt_id' => (string) Str::uuid(), 'name' => 'Comercial',
        ])->assertOk()->assertJsonPath('status', 'awaiting_pairing');
        $this->assertNotSame($old->id, $response->json('instance_id'));
        $this->assertDatabaseHas('whatsapp_instances', ['id' => $response->json('instance_id'), 'organization_id' => $target->organization_id, 'name' => 'Comercial']);
        $this->assertAuthenticatedAs($operator);
    }

    public function test_configuration_support_can_remove_logically_with_confirmation_and_audit(): void
    {
        [$operator, $target, $channel] = $this->access();
        $this->deleteJson(route('settings.whatsapp-instances.destroy', $channel))->assertUnprocessable();
        $this->assertTrue($channel->fresh()->is_active);
        $this->delete(route('settings.whatsapp-instances.destroy', $channel), ['confirmation' => 'remove'])
            ->assertRedirect(route('settings.whatsapp-instances.index'));
        $this->assertFalse($channel->fresh()->is_active);
        $this->assertDatabaseHas('whatsapp_instances', ['id' => $channel->id, 'organization_id' => $target->organization_id]);
        $this->assertDatabaseHas('platform_audit_logs', [
            'actor_id' => $operator->id, 'target_user_id' => $target->id, 'action' => 'support.request',
            'route' => 'settings.whatsapp-instances.destroy', 'http_status' => 302,
        ]);
        $this->assertDatabaseHas('onboarding_events', ['organization_id' => $target->organization_id, 'type' => 'onboarding.channel_removed']);
        $this->assertAuthenticatedAs($operator);
        Http::assertNothingSent();
    }

    public function test_read_only_support_blocks_connection_polling_and_removal(): void
    {
        [$operator, , $channel] = $this->access('view');
        $this->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr', 'instance_id' => $channel->id])->assertForbidden();
        $this->getJson(route('onboarding.whatsapp.status', ['instance_id' => $channel->id]))->assertForbidden();
        $this->deleteJson(route('settings.whatsapp-instances.destroy', $channel), ['confirmation' => 'remove'])->assertForbidden();
        foreach (['onboarding.whatsapp.connect', 'onboarding.whatsapp.status', 'settings.whatsapp-instances.destroy'] as $route) {
            $this->assertDatabaseHas('platform_audit_logs', ['actor_id' => $operator->id, 'action' => 'view.blocked', 'route' => $route, 'http_status' => 403]);
        }
        $this->assertTrue($channel->fresh()->is_active);
        Http::assertNothingSent();
    }

    public function test_configuration_support_cannot_touch_another_tenants_channel(): void
    {
        [$operator] = $this->access();
        $other = Organization::create(['name' => 'Other', 'is_active' => true]);
        $channel = $this->channel($other);
        $this->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr', 'intent' => 'reconnect', 'instance_id' => $channel->id])->assertNotFound();
        $this->getJson(route('onboarding.whatsapp.status', ['instance_id' => $channel->id]))->assertNotFound();
        $this->deleteJson(route('settings.whatsapp-instances.destroy', $channel), ['confirmation' => 'remove'])->assertForbidden();
        $this->assertTrue($channel->fresh()->is_active);
        $this->assertAuthenticatedAs($operator);
        Http::assertNothingSent();
    }

    public function test_configuration_support_preserves_entitlement_checks(): void
    {
        [, $target, $channel] = $this->access();
        $target->organization->license->update(['snapshot' => ['valid' => true, 'entitlements' => ['conversations' => true, 'evolution' => false], 'modules' => ['conversations']]]);
        $this->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr', 'intent' => 'reconnect', 'instance_id' => $channel->id])
            ->assertForbidden()->assertJsonPath('code', 'entitlement');
        Http::assertNothingSent();
    }

    public function test_configuration_support_does_not_gain_message_test_or_meta_disconnect_permissions(): void
    {
        [, , $channel] = $this->access();
        foreach (['settings.whatsapp-instances.test', 'settings.whatsapp-instances.test-email', 'settings.whatsapp-instances.disconnect-meta'] as $route) {
            $this->postJson(route($route, $channel))->assertForbidden();
        }
        Http::assertNothingSent();
    }

    public function test_configuration_support_still_requires_target_management_permission(): void
    {
        [, $target, $channel] = $this->access();
        $target->update(['role' => 'attendant']);
        $this->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr', 'instance_id' => $channel->id])->assertForbidden();
        $this->getJson(route('onboarding.whatsapp.status', ['instance_id' => $channel->id]))->assertForbidden();
        $this->deleteJson(route('settings.whatsapp-instances.destroy', $channel), ['confirmation' => 'remove'])->assertForbidden();
        $this->assertTrue($channel->fresh()->is_active);
        Http::assertNothingSent();
    }

    #[DataProvider('invalidSessions')]
    public function test_configuration_support_rechecks_session_validity(string $invalid): void
    {
        [$operator, $target, $channel] = $this->access();
        $access = PlatformAccessSession::sole();
        match ($invalid) {
            'expired' => $access->update(['expires_at' => now()->subMinute()]),
            'ended' => $access->update(['ended_at' => now()]),
            'operator_revoked' => $operator->forceFill(['is_platform_admin' => false])->save(),
            'tenant_changed' => $target->update(['organization_id' => Organization::create(['name' => 'Other', 'is_active' => true])->id]),
        };
        $this->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr', 'instance_id' => $channel->id])->assertForbidden();
        $this->assertTrue($channel->fresh()->is_active);
        Http::assertNothingSent();
    }

    public static function invalidSessions(): array
    {
        return array_map(fn ($value) => [$value], ['expired', 'ended', 'operator_revoked', 'tenant_changed']);
    }

    public function test_support_rejects_connection_and_poll_from_a_screen_for_another_tenant(): void
    {
        [$operator, , $channel] = $this->access();
        $other = Organization::create(['name' => 'Other client tab', 'is_active' => true]);
        $headers = ['X-Organization-ID' => (string) $other->id];
        $this->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr', 'intent' => 'add', 'attempt_id' => (string) Str::uuid()], $headers)
            ->assertConflict()->assertJsonPath('code', 'organization_context_changed');
        $this->getJson(route('onboarding.whatsapp.status', ['instance_id' => $channel->id]), $headers)
            ->assertConflict()->assertJsonPath('code', 'organization_context_changed');
        $this->assertDatabaseCount('whatsapp_instances', 1);
        $this->assertAuthenticatedAs($operator);
        Http::assertNothingSent();
    }

    public function test_context_is_not_a_tenant_selector_and_matching_context_still_uses_tenant_binding(): void
    {
        [, $target, $channel] = $this->access();
        $headers = ['X-Organization-ID' => (string) $target->organization_id];
        $this->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr', 'organization_id' => 99999], $headers)
            ->assertConflict()->assertJsonPath('code', 'organization_context_changed');
        $other = Organization::create(['name' => 'Other', 'is_active' => true]);
        $foreign = $this->channel($other);
        $this->getJson(route('onboarding.whatsapp.status', ['instance_id' => $foreign->id]), $headers)->assertNotFound();
        Http::assertNothingSent();
        $this->fakeProvider();
        $this->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr', 'intent' => 'reconnect', 'instance_id' => $channel->id, 'confirm_organization' => true], $headers)
            ->assertOk()->assertJsonPath('instance_id', $channel->id);
    }

    public function test_invalid_context_never_starts_a_provider_operation(): void
    {
        $this->access();
        foreach (['0', '-1', 'invalid', '1.0'] as $context) {
            $this->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr'], ['X-Organization-ID' => $context])
                ->assertConflict()->assertJsonPath('code', 'organization_context_changed');
        }
        $this->assertDatabaseCount('whatsapp_instances', 1);
        Http::assertNothingSent();
    }

    public function test_stale_tenant_context_blocks_meta_before_configuration_or_consent(): void
    {
        [, $target] = $this->access();
        $this->post('/platform/view/stop')->assertRedirect();
        $this->actingAs($target);
        $other = Organization::create(['name' => 'Another screen', 'is_active' => true]);
        $headers = ['X-Organization-ID' => (string) $other->id];
        $this->getJson(route('settings.whatsapp.meta.configuration'), $headers)
            ->assertConflict()->assertJsonPath('code', 'organization_context_changed');
        $this->postJson(route('settings.whatsapp.meta.connect'), [], $headers)
            ->assertConflict()->assertJsonPath('code', 'organization_context_changed');
        Http::assertNothingSent();
    }

    public function test_operator_without_tenant_cannot_fall_back_to_first_company(): void
    {
        [$operator] = $this->access();
        $this->post('/platform/view/stop')->assertRedirect();
        $this->actingAs($operator)->get(route('settings.whatsapp-instances.index'))->assertForbidden();
        $this->post(route('settings.whatsapp-instances.store'), [])->assertForbidden();
        $this->assertDatabaseCount('whatsapp_instances', 1);
        Http::assertNothingSent();
    }

    public function test_contextual_qr_request_requires_explicit_company_confirmation(): void
    {
        [, $target] = $this->access();
        $this->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr'], ['X-Organization-ID' => (string) $target->organization_id])
            ->assertUnprocessable()->assertJsonValidationErrors('confirm_organization');
        $this->assertDatabaseCount('whatsapp_instances', 1);
        Http::assertNothingSent();
    }

    private function access(string $mode = 'configure'): array
    {
        $org = Organization::create(['name' => 'Tenant', 'is_active' => true, 'plan' => Organization::PLAN_ESSENTIAL, 'licensing_status' => 'licensed', 'licensing_external_id' => (string) Str::uuid()]);
        OrganizationLicense::create([
            'organization_id' => $org->id, 'erpro_tenant_id' => $org->licensing_external_id,
            'credentials' => ['client_id' => 'fake', 'client_secret' => 'fake'],
            'snapshot' => ['valid' => true, 'status' => 'licensed', 'entitlements' => ['conversations' => true, 'evolution' => true], 'modules' => ['conversations', 'evolution']],
            'checked_at' => now(), 'last_check_attempt_at' => now(), 'last_validated_at' => now(), 'valid_until' => now()->addHour(),
        ]);
        $operator = User::factory()->create(['organization_id' => null, 'is_active' => true, 'email_verified_at' => now()]);
        $operator->forceFill(['is_platform_admin' => true])->save();
        $target = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN, 'is_active' => true, 'email_verified_at' => now()]);
        $channel = $this->channel($org);
        $this->actingAs($operator)->post(route('platform.view.start', $org), [
            'user_id' => $target->id, 'access_mode' => $mode, 'reason' => 'Configurar canal solicitado pelo cliente', 'current_password' => 'password',
        ])->assertRedirect();

        return [$operator, $target, $channel];
    }

    private function channel(Organization $org): WhatsappInstance
    {
        return WhatsappInstance::create([
            'organization_id' => $org->id, 'name' => 'Existing', 'provider' => 'evolution_go', 'instance_key' => (string) Str::uuid(),
            'remote_instance_id' => (string) Str::uuid(), 'base_url' => 'http://evolution.test', 'api_key' => 'fake-token',
            'phone_number' => '5511999994257', 'is_active' => true, 'status' => 'disconnected', 'settings' => ['driver' => 'evolution_go_native'],
        ]);
    }

    private function fakeProvider(): void
    {
        Http::fake([
            'http://evolution.test/instance/create' => Http::response(['data' => ['id' => (string) Str::uuid(), 'token' => 'fake-token']]),
            'http://evolution.test/instance/connect' => Http::response(['data' => ['Qrcode' => 'fake-qr']]),
            'http://evolution.test/instance/qr' => Http::response(['data' => ['Qrcode' => 'fake-qr']]),
            'http://evolution.test/instance/status' => Http::response(['data' => ['Connected' => false, 'LoggedIn' => false]]),
        ]);
    }
}
