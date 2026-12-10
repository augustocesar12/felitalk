<?php

namespace Tests\Feature;

use App\Models\AutomationWebhook;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\DomainEvent;
use App\Models\EventDelivery;
use App\Models\IntegrationApplication;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\PlatformAccessSession;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlatformAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $org = Organization::create(['name' => 'Empresa teste', 'is_active' => true, 'plan' => 'pro']);
        $operator = User::factory()->create(['organization_id' => null, 'is_active' => true]);
        $operator->forceFill(['is_platform_admin' => true])->save();
        $target = User::factory()->create(['organization_id' => $org->id, 'role' => 'admin', 'is_active' => true]);
        $dept = Department::create(['organization_id' => $org->id, 'name' => 'Atendimento', 'slug' => 'main', 'is_default' => true, 'is_active' => true]);
        $contact = Contact::create(['organization_id' => $org->id, 'name' => 'Contato', 'phone' => '5511999999999', 'is_active' => true]);
        $conversation = Conversation::create(['organization_id' => $org->id, 'contact_id' => $contact->id, 'current_department_id' => $dept->id,
            'origin' => 'whatsapp', 'metadata' => ['channel_phone_number' => '5511888888888'], 'status' => 'waiting', 'unread_count' => 1, 'opened_at' => now()]);
        ConversationMessage::create(['organization_id' => $org->id, 'conversation_id' => $conversation->id,
            'department_id' => $dept->id, 'direction' => 'inbound', 'sender_type' => 'contact', 'message_type' => 'text', 'body' => 'Mensagem privada', 'status' => 'received', 'received_at' => now()]);

        return [$operator, $org, $target, $conversation];
    }

    public function test_platform_is_denied_to_tenant_admin_and_anonymous(): void
    {
        [, $org, $target] = $this->fixture();
        $this->get('/platform')->assertRedirect('/login');
        $this->actingAs($target)->get('/platform')->assertForbidden();
        $this->get('/platform/organizations/'.$org->id)->assertForbidden();
        $this->get('/platform/audit')->assertForbidden();
        $this->post('/platform/organizations/'.$org->id.'/view', ['user_id' => $target->id, 'reason' => 'Tentar escalar privilegios'])->assertForbidden();
    }

    public function test_operator_without_tenant_can_open_metrics_and_company(): void
    {
        [$operator, $org] = $this->fixture();
        $this->actingAs($operator)->get('/platform')->assertOk()->assertSee('Visão geral')->assertDontSee('Mensagem privada');
        $this->get('/platform/organizations')->assertOk()->assertSee('Empresa teste');
        $this->get('/platform/organizations/'.$org->id)->assertOk()->assertSee('Acesso assistido ao cliente');
        $this->get('/platform/automations')->assertOk()->assertSee('Para que serve esta tela?')->assertSee('Abrir guia completo de operação');
        $this->get('/platform/automations/guide')->assertOk()->assertSee('Sequência segura de implantação')->assertSee('Rollback imediato');
        $this->get('/')->assertRedirect('/platform');
    }

    public function test_operations_screen_exposes_safe_indicators_only_to_super_admin(): void
    {
        [$operator, $organization, $tenantAdmin, $conversation] = $this->fixture();
        DomainEvent::create([
            'event_id' => (string) Str::uuid(),
            'organization_id' => $organization->id,
            'conversation_id' => $conversation->id,
            'type' => 'message.send_requested',
            'deduplication_key' => 'operations-screen-test',
            'payload' => ['secret' => 'domain-event-secret'],
            'status' => 'failed',
            'error' => 'provider-secret-error',
        ]);
        ConversationMessage::create([
            'organization_id' => $organization->id,
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'message_type' => 'text',
            'body' => 'Conteúdo que não pode aparecer',
            'status' => 'sending',
            'payload' => ['delivery_uncertain' => true, 'token' => 'message-secret-token'],
        ]);
        \DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'rabbitmq',
            'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\SendTenantActivationEmails', 'secret' => 'job-secret-token']),
            'exception' => 'Exception containing private-data',
            'failed_at' => now(),
        ]);

        $this->actingAs($operator)->get(route('platform.operations'))->assertOk()
            ->assertSee('Diagnóstico e registros')
            ->assertSee('SendTenantActivationEmails')
            ->assertSee('Envios que exigem conferência')
            ->assertDontSee('Conteúdo que não pode aparecer')
            ->assertDontSee('domain-event-secret')
            ->assertDontSee('message-secret-token')
            ->assertDontSee('job-secret-token')
            ->assertDontSee('private-data');

        $this->actingAs($tenantAdmin)->get(route('platform.operations'))->assertForbidden();
        auth()->logout();
        $this->get(route('platform.operations'))->assertRedirect(route('login'));
    }

    public function test_tenant_hard_deletion_is_disabled_by_default(): void
    {
        [$operator, $organization] = $this->fixture();
        $this->actingAs($operator)->delete(route('platform.organizations.destroy', $organization), [
            'current_password' => 'password',
            'organization_name' => $organization->name,
            'acknowledge_remote_resources' => '1',
        ])->assertSessionHas('error');
        $this->assertDatabaseHas('organizations', ['id' => $organization->id]);
    }

    public function test_super_admin_can_delete_test_tenant_with_strong_confirmation_and_audit(): void
    {
        config()->set('platform.tenant_deletion_enabled', true);
        [$operator, $organization, $target, $conversation] = $this->fixture();

        $this->actingAs($operator)->delete(route('platform.organizations.destroy', $organization), [
            'current_password' => 'password',
            'organization_name' => 'nome incorreto',
            'acknowledge_remote_resources' => '1',
        ])->assertSessionHasErrors('organization_name');
        $this->assertDatabaseHas('organizations', ['id' => $organization->id]);

        $this->delete(route('platform.organizations.destroy', $organization), [
            'current_password' => 'password',
            'organization_name' => $organization->name,
            'acknowledge_remote_resources' => '1',
        ])->assertRedirect(route('platform.organizations'))->assertSessionHas('success');

        $this->assertDatabaseMissing('organizations', ['id' => $organization->id]);
        $this->assertDatabaseMissing('users', ['id' => $target->id]);
        $this->assertDatabaseMissing('conversations', ['id' => $conversation->id]);
        $this->assertDatabaseHas('platform_audit_logs', [
            'actor_id' => $operator->id,
            'organization_id' => $organization->id,
            'action' => 'organization.hard_deleted',
        ]);
    }

    public function test_dashboard_lists_login_emails_and_filters_accounts(): void
    {
        [$operator, $org, $target] = $this->fixture();
        $this->actingAs($operator)->get('/platform')->assertOk()
            ->assertSee('Contas e e-mails de login')->assertSee($operator->email)
            ->assertSee($target->email)->assertSee($org->name)->assertDontSee($target->password);
        $this->get('/platform?account_search='.urlencode($target->email))->assertOk()
            ->assertViewHas('accounts', fn ($accounts) => $accounts->total() === 1 && $accounts->first()->id === $target->id);
        $this->get('/platform?account_search=no-matching-account')->assertOk()->assertSee('Nenhuma conta encontrada.');
        User::factory()->count(16)->create(['organization_id' => $org->id]);
        $this->get('/platform')->assertOk()->assertViewHas('accounts', fn ($accounts) => $accounts->count() === 15 && $accounts->total() === 18);
        $this->actingAs($target)->get('/platform?account_search='.urlencode($operator->email))->assertForbidden();
    }

    public function test_preview_preserves_actor_and_unread_messages_and_blocks_writes(): void
    {
        [$operator, $org, $target, $conversation] = $this->fixture();
        Http::preventStrayRequests();
        $license = OrganizationLicense::create(['organization_id' => $org->id,
            'erpro_tenant_id' => 'test', 'credentials' => [], 'checked_at' => now()->subDay(),
            'valid_until' => now()->addDay(), 'snapshot' => ['valid' => true, 'modules' => ['crm']]]);
        $checkedAt = $license->checked_at->toISOString();
        $this->actingAs($operator)->post('/platform/organizations/'.$org->id.'/view', ['user_id' => $target->id, 'reason' => 'Diagnostico da fila do cliente'])->assertRedirect('/conversations');
        $this->get('/conversations')->assertOk()->assertSee('Somente leitura')->assertSee('Voltar ao super admin');
        $this->get('/conversations/'.$conversation->id)->assertOk()->assertSee('Mensagem privada');
        $this->getJson('/conversations/'.$conversation->id.'/messages/latest')->assertOk();
        $this->assertNull(ConversationMessage::sole()->read_at);
        $this->assertSame(1, $conversation->fresh()->unread_count);
        $this->assertSame($checkedAt, $license->fresh()->checked_at->toISOString());
        $this->assertAuthenticatedAs($operator);
        $this->postJson('/conversations/'.$conversation->id.'/messages', ['body' => 'Proibido'])->assertForbidden();
        $this->get('/settings/organization')->assertForbidden();
        $this->assertDatabaseCount('conversation_messages', 1);
        $this->assertDatabaseHas('platform_audit_logs', ['actor_id' => $operator->id, 'target_user_id' => $target->id, 'action' => 'view.blocked']);
        $this->post('/platform/view/stop')->assertRedirect('/platform');
        $this->assertNotNull(PlatformAccessSession::sole()->ended_at);
        $this->assertAuthenticatedAs($operator);
        Http::assertNothingSent();
    }

    public function test_preview_rechecks_expiry_revocation_and_tenant_binding(): void
    {
        [$operator, $org, $target] = $this->fixture();
        $other = Organization::create(['name' => 'Outra', 'is_active' => true]);
        $this->actingAs($operator)->post('/platform/organizations/'.$other->id.'/view', ['user_id' => $target->id, 'reason' => 'Diagnostico autorizado'])->assertNotFound();
        $this->post('/platform/organizations/'.$org->id.'/view', ['user_id' => $target->id, 'reason' => 'Diagnostico autorizado'])->assertRedirect();
        $this->travel(31)->minutes();
        $this->get('/conversations')->assertForbidden();
        $this->assertNotNull(PlatformAccessSession::sole()->ended_at);
        $this->post('/platform/organizations/'.$org->id.'/view', ['user_id' => $target->id, 'reason' => 'Diagnostico autorizado'])->assertRedirect();
        $operator->forceFill(['is_platform_admin' => false])->save();
        $this->get('/platform')->assertForbidden();
        $this->get('/conversations')->assertForbidden();
    }

    public function test_super_admin_can_start_audited_configuration_support_for_tenant_admin_only(): void
    {
        [$operator, $org, $target, $conversation] = $this->fixture();

        $this->actingAs($operator)->from('/platform/organizations/'.$org->id)
            ->post('/platform/organizations/'.$org->id.'/view', [
                'user_id' => $target->id,
                'access_mode' => 'configure',
                'reason' => 'Ajustar configuração solicitada pelo cliente',
            ])->assertRedirect('/platform/organizations/'.$org->id)->assertSessionHasErrors('current_password');

        $this->post('/platform/organizations/'.$org->id.'/view', [
            'user_id' => $target->id,
            'access_mode' => 'configure',
            'reason' => 'Ajustar configuração solicitada pelo cliente',
            'current_password' => 'password',
        ])->assertRedirect(route('settings.organization.edit'));

        $access = PlatformAccessSession::sole();
        $this->assertSame('configure', $access->access_mode);
        $this->assertTrue($access->expires_at->between(now()->addMinutes(14), now()->addMinutes(16)));
        $this->get(route('settings.organization.edit'))->assertOk()->assertSee('Edição temporária auditada');
        $this->put(route('settings.organization.update'), [
            'name' => 'Empresa configurada',
            'timezone' => 'America/Sao_Paulo',
        ])->assertRedirect(route('settings.organization.edit'));
        $this->assertSame('Empresa configurada', $org->fresh()->name);
        $this->get('/conversations')->assertForbidden();
        $this->postJson('/conversations/'.$conversation->id.'/messages', ['body' => 'Proibido'])->assertForbidden();
        $this->put(route('settings.attendants.update', $target), [
            'name' => $target->name,
            'email' => $target->email,
            'role' => 'admin',
            'password' => 'senha-trocada',
        ])->assertForbidden();
        $this->assertTrue(password_verify('password', $target->fresh()->password));
        $this->assertDatabaseCount('conversation_messages', 1);
        $this->assertDatabaseHas('platform_audit_logs', [
            'actor_id' => $operator->id,
            'organization_id' => $org->id,
            'action' => 'support.request',
            'route' => 'settings.organization.update',
            'http_status' => 302,
        ]);
        $this->assertDatabaseHas('platform_audit_logs', [
            'actor_id' => $operator->id,
            'organization_id' => $org->id,
            'action' => 'support.blocked',
            'route' => 'conversations.messages.store',
            'http_status' => 403,
        ]);
        $this->assertAuthenticatedAs($operator);
    }

    public function test_configuration_support_rejects_non_admin_target(): void
    {
        [$operator, $org] = $this->fixture();
        $attendant = User::factory()->create([
            'organization_id' => $org->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);

        $this->actingAs($operator)->post('/platform/organizations/'.$org->id.'/view', [
            'user_id' => $attendant->id,
            'access_mode' => 'configure',
            'reason' => 'Tentativa de suporte sem administrador',
            'current_password' => 'password',
        ])->assertForbidden();

        $this->assertDatabaseCount('platform_access_sessions', 0);
    }

    public function test_platform_flag_cannot_be_mass_assigned_or_changed_by_tenant_admin(): void
    {
        [$operator, $org, $target] = $this->fixture();
        $target->fill(['is_platform_admin' => true]);
        $this->assertFalse($target->isSuperAdmin());
        $operator->forceFill(['organization_id' => $org->id])->save();
        $this->actingAs($target)->get('/settings/attendants/'.$operator->id.'/edit')->assertForbidden();
        $this->put('/settings/attendants/'.$operator->id, ['password' => 'hacked-password'])->assertForbidden();
    }

    public function test_grant_preserves_password_and_revoke_still_allows_logout(): void
    {
        [$operator, $org, $target] = $this->fixture();
        $password = $operator->password;
        $this->artisan('platform:grant', ['email' => $operator->email])->assertSuccessful();
        $this->assertSame($password, $operator->fresh()->password);
        $this->actingAs($operator)->post('/platform/organizations/'.$org->id.'/view', ['user_id' => $target->id, 'reason' => 'Diagnostico autorizado'])->assertRedirect();
        $this->artisan('platform:revoke', ['email' => $operator->email])->assertSuccessful();
        $this->post('/logout')->assertRedirect();
        $this->assertGuest();
    }

    public function test_super_admin_configures_allowed_hosts_and_customer_n8n_flow(): void
    {
        [$operator, $org] = $this->fixture();
        $this->actingAs($operator)->put('/platform/automations/hosts', [
            'hosts' => "n8n.example.com\nautomation.example.com",
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['n8n.example.com', 'automation.example.com'], PlatformSetting::where('key', 'automation_webhook_hosts')->value('value'));

        $this->post('/platform/organizations/'.$org->id.'/automation-webhooks', [
            'event_name' => 'message.received', 'webhook_url' => 'https://n8n.example.com/webhook/customer-a',
            'secret' => str_repeat('s', 64), 'is_active' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $hook = AutomationWebhook::sole();
        $this->assertSame(str_repeat('s', 64), $hook->secret);
        $this->assertGreaterThan(255, strlen((string) $hook->getRawOriginal('secret')));
        Http::fake(['https://n8n.example.com/*' => Http::response('', 204)]);
        $this->post('/platform/organizations/'.$org->id.'/automation-webhooks/'.$hook->id.'/test')->assertRedirect();
        $this->put('/platform/organizations/'.$org->id.'/automation-webhooks/'.$hook->id, [
            'name' => 'Workflow principal', 'event_name' => 'message.received',
            'environment' => 'production', 'release_status' => 'production', 'workflow_version' => '1.0.0',
            'webhook_url' => 'https://n8n.example.com/webhook/customer-a', 'is_active' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->put('/platform/organizations/'.$org->id.'/automation-engine', ['engine' => 'external'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('external', $org->fresh()->settings['automation_engine']);
        $this->assertDatabaseHas('platform_audit_logs', ['actor_id' => $operator->id, 'organization_id' => $org->id, 'action' => 'automation.engine_updated']);
    }

    public function test_super_admin_can_select_and_create_a_transcription_receiver(): void
    {
        [$operator, $org] = $this->fixture();
        PlatformSetting::create(['key' => 'automation_webhook_hosts', 'value' => ['n8n.example.com']]);

        $this->actingAs($operator)->get('/platform/organizations/'.$org->id)
            ->assertOk()
            ->assertSee('<option>message.transcribed</option>', false);

        $this->post('/platform/organizations/'.$org->id.'/automation-webhooks', [
            'name' => 'Transcrição de áudio',
            'event_name' => 'message.transcribed',
            'environment' => 'testing',
            'release_status' => 'homologation',
            'workflow_version' => '1.10.0',
            'webhook_url' => 'https://n8n.example.com/webhook/audio',
            'secret' => str_repeat('a', 64),
            'is_active' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('automation_webhooks', [
            'organization_id' => $org->id,
            'event_name' => 'message.transcribed',
            'environment' => 'testing',
            'release_status' => 'homologation',
            'workflow_version' => '1.10.0',
            'is_active' => true,
        ]);
    }

    public function test_super_admin_can_enable_n8n_for_an_essential_customer_without_a_debug_error(): void
    {
        [$operator, $org] = $this->fixture();
        $org->update(['plan' => 'essential']);
        PlatformSetting::create(['key' => 'automation_webhook_hosts', 'value' => ['n8n.example.com']]);
        AutomationWebhook::create(['organization_id' => $org->id, 'event_name' => 'message.received',
            'webhook_url' => 'https://n8n.example.com/webhook/essential', 'secret' => str_repeat('x', 32), 'is_active' => true]);

        $this->actingAs($operator)->put('/platform/organizations/'.$org->id.'/automation-engine', [
            'engine' => 'external', 'automation_enabled' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $org->refresh();
        $this->assertSame('external', $org->settings['automation_engine']);
        $this->assertTrue($org->settings['feature_overrides']['automation_advanced']);
        $this->assertTrue($org->hasFeature('automation_advanced'));
    }

    public function test_external_engine_validation_returns_to_form_instead_of_rendering_an_exception(): void
    {
        [$operator, $org] = $this->fixture();
        $org->update(['plan' => 'essential']);

        $this->actingAs($operator)->from('/platform/organizations/'.$org->id)
            ->put('/platform/organizations/'.$org->id.'/automation-engine', [
                'engine' => 'external', 'automation_enabled' => '0',
            ])->assertRedirect('/platform/organizations/'.$org->id)->assertSessionHasErrors('engine');
    }

    public function test_n8n_configuration_rejects_unapproved_hosts_and_cross_tenant_updates(): void
    {
        [$operator, $org] = $this->fixture();
        $other = Organization::create(['name' => 'Outra empresa', 'is_active' => true, 'plan' => 'pro']);
        $hook = AutomationWebhook::create(['organization_id' => $other->id, 'event_name' => 'message.received',
            'webhook_url' => 'https://n8n.example.com/webhook/other', 'secret' => str_repeat('x', 32), 'is_active' => true]);

        $this->actingAs($operator)->post('/platform/organizations/'.$org->id.'/automation-webhooks', [
            'event_name' => 'message.received', 'webhook_url' => 'https://evil.example/webhook',
            'secret' => str_repeat('s', 32), 'is_active' => '1',
        ])->assertSessionHasErrors('webhook_url');
        $this->put('/platform/organizations/'.$org->id.'/automation-webhooks/'.$hook->id, [
            'event_name' => 'message.received', 'webhook_url' => 'https://n8n.example.com/webhook/changed',
        ])->assertNotFound();
    }

    public function test_super_admin_creates_and_rotates_customer_api_credentials(): void
    {
        [$operator, $org] = $this->fixture();
        $response = $this->actingAs($operator)->post('/platform/organizations/'.$org->id.'/integration-applications', [
            'name' => 'n8n principal', 'origin' => 'https://n8n.example.com',
            'permissions' => ['read', 'messages:send'],
        ])->assertRedirect()->assertSessionHas('integration_credentials');
        $firstSecret = $response->getSession()->get('integration_credentials')['secret'];
        $application = IntegrationApplication::sole();
        $this->assertTrue(hash_equals($application->secret_hash, hash('sha256', $firstSecret)));

        $response = $this->put('/platform/organizations/'.$org->id.'/integration-applications/'.$application->id, [
            'permissions' => ['read', 'crm:write'], 'is_active' => '1', 'rotate_secret' => '1',
        ])->assertRedirect()->assertSessionHas('integration_credentials');
        $newSecret = $response->getSession()->get('integration_credentials')['secret'];
        $this->assertNotSame($firstSecret, $newSecret);
        $this->assertSame(['read', 'crm:write'], $application->fresh()->permissions);
    }

    public function test_super_admin_can_configure_fallback_and_recover_a_failed_delivery(): void
    {
        [$operator, $org] = $this->fixture();
        $this->actingAs($operator)->put('/platform/organizations/'.$org->id.'/automation-configuration', [
            'request_timeout_seconds' => 15, 'failure_threshold' => 2, 'fallback_action' => 'internal',
            'operation_mode' => 'assisted', 'human_handoff_after' => 4,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, $org->fresh()->settings['automation_configuration']['failure_threshold']);

        $hook = AutomationWebhook::create(['organization_id' => $org->id, 'name' => 'Teste', 'event_name' => 'message.received',
            'webhook_url' => 'https://n8n.example.com/hook', 'secret' => str_repeat('x', 32), 'is_active' => true]);
        $event = DomainEvent::create(['event_id' => (string) Str::uuid(), 'organization_id' => $org->id,
            'type' => 'message.received', 'deduplication_key' => 'delivery-test', 'payload' => [], 'status' => 'completed']);
        $delivery = EventDelivery::create(['domain_event_id' => $event->id, 'automation_webhook_id' => $hook->id,
            'status' => 'failed', 'attempts' => 6, 'failure_reason' => 'http_error']);

        $this->get('/platform/automations/deliveries')->assertOk()->assertSee('message.received')->assertSee('Reenviar');
        $this->post('/platform/automations/deliveries/'.$delivery->id.'/retry')->assertRedirect();
        $this->assertSame('pending', $delivery->fresh()->status);
        $this->assertSame(0, $delivery->fresh()->attempts);
    }
}
