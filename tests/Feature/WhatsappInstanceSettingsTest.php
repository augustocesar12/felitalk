<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Notifications\PortalAlertNotification;
use App\Services\WhatsApp\AutomationSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsappInstanceSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_lists_whatsapp_instances(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'WhatsApp Secretaria',
            'provider' => 'evolution_go',
            'instance_key' => 'secretaria',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret-key',
            'status' => 'pending',
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get('/settings/whatsapp-instances')
            ->assertOk()
            ->assertSee('WhatsApp Secretaria')
            ->assertDontSee('secret-key');
    }

    public function test_verify_native_go_uses_provider_login_state_without_disconnecting_session(): void
    {
        $organization = Organization::query()->create(['name' => 'Empresa', 'timezone' => 'America/Sao_Paulo', 'is_active' => true]);
        $admin = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id, 'name' => 'Canal', 'provider' => 'evolution_go',
            'instance_key' => 'canal', 'remote_instance_id' => 'remote-1',
            'base_url' => 'https://evolution.example.test', 'api_key' => 'token',
            'settings' => ['driver' => 'evolution_go_native'], 'status' => 'connected', 'is_active' => true,
        ]);
        config()->set('services.evolution_go.base_url', 'https://evolution.example.test');
        Http::fake(['https://evolution.example.test/instance/status' => Http::response([
            'data' => ['LoggedIn' => true, 'Connected' => true],
        ]), 'https://evolution.example.test/instance/info/*' => Http::response(['data' => ['jid' => '5511999998598@s.whatsapp.net']])]);

        $this->actingAs($admin)->post(route('settings.whatsapp-instances.test', $instance))
            ->assertRedirect(route('settings.whatsapp-instances.index'));

        $this->assertSame('connected', $instance->fresh()->status);
        $this->assertSame('5511999998598', $instance->fresh()->phone_number);
        Http::assertSentCount(2);
    }

    public function test_verify_native_go_keeps_current_status_when_provider_request_fails(): void
    {
        $organization = Organization::query()->create(['name' => 'Empresa', 'timezone' => 'America/Sao_Paulo', 'is_active' => true]);
        $admin = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id, 'name' => 'Canal', 'provider' => 'evolution_go',
            'instance_key' => 'canal', 'remote_instance_id' => 'remote-1',
            'base_url' => 'https://evolution.example.test', 'api_key' => 'token',
            'settings' => ['driver' => 'evolution_go_native'], 'status' => 'connected', 'is_active' => true,
        ]);
        Http::fake(['https://evolution.example.test/instance/status' => Http::response(['error' => 'temporary'], 503)]);

        $this->actingAs($admin)->post(route('settings.whatsapp-instances.test', $instance))
            ->assertRedirect(route('settings.whatsapp-instances.index'));

        $this->assertSame('connected', $instance->fresh()->status);
    }

    public function test_it_creates_whatsapp_instance_with_encrypted_api_key(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->post('/settings/whatsapp-instances', [
                'name' => 'WhatsApp Principal',
                'provider' => 'evolution_go',
                'instance_key' => 'principal',
                'base_url' => 'https://evolution.example.test',
                'api_key' => 'plain-secret',
                'phone_number' => '5511999999999',
                'status' => 'pending',
                'is_active' => '1',
            ])->assertRedirect('/settings/whatsapp-instances');

        $instance = WhatsappInstance::query()->firstOrFail();

        $this->assertSame('plain-secret', $instance->api_key);
        $this->assertDatabaseMissing('whatsapp_instances', [
            'api_key' => 'plain-secret',
        ]);
    }

    public function test_it_updates_instance_without_requiring_api_key_again(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'WhatsApp Antigo',
            'provider' => 'evolution_go',
            'instance_key' => 'principal',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret-key',
            'status' => 'pending',
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->put("/settings/whatsapp-instances/{$instance->id}", [
                'name' => 'WhatsApp Atualizado',
                'provider' => 'evolution_go',
                'instance_key' => 'principal',
                'base_url' => 'https://evolution.example.test',
                'api_key' => '',
                'phone_number' => '',
                'status' => 'connected',
                'is_active' => '1',
            ])->assertRedirect('/settings/whatsapp-instances');

        $instance->refresh();

        $this->assertSame('WhatsApp Atualizado', $instance->name);
        $this->assertSame('secret-key', $instance->api_key);
        $this->assertSame('connected', $instance->status);
    }

    public function test_reception_reduction_is_explicit_persisted_and_tenant_scoped(): void
    {
        $organization = Organization::create(['name' => 'Pilot', 'is_active' => true]);
        $admin = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN]);
        $payload = ['name' => 'Pilot channel', 'provider' => 'evolution_go', 'instance_key' => 'pilot',
            'base_url' => 'https://evolution.example.test', 'api_key' => 'test-key', 'status' => 'pending', 'is_active' => '1'];
        $this->actingAs($admin)->post('/settings/whatsapp-instances', $payload)->assertRedirect('/settings/whatsapp-instances');
        $instance = WhatsappInstance::firstOrFail();
        $service = app(AutomationSettingsService::class);
        $this->assertFalse($service->resolve($instance)['reduce_redundant_reception_messages']);
        $url = '/settings/whatsapp-instances/'.$instance->id;
        $this->put($url, $payload + ['reduce_redundant_reception_messages' => '1'])->assertRedirect('/settings/whatsapp-instances');
        $this->assertTrue($service->resolve($instance->fresh())['reduce_redundant_reception_messages']);
        $this->get($url.'/edit')->assertOk()->assertSee('reduce_redundant_reception_messages', false);
        $this->put($url, $payload)->assertRedirect('/settings/whatsapp-instances');
        $this->assertTrue($service->resolve($instance->fresh())['reduce_redundant_reception_messages']);
        $this->put($url, $payload + ['reduce_redundant_reception_messages' => 'not-a-boolean'])->assertSessionHasErrors('reduce_redundant_reception_messages');
        $foreign = Organization::create(['name' => 'Other', 'is_active' => true]);
        $otherAdmin = User::factory()->create(['organization_id' => $foreign->id, 'role' => User::ROLE_ADMIN]);
        $this->actingAs($otherAdmin)->put($url, $payload + ['reduce_redundant_reception_messages' => '0'])->assertForbidden();
        $this->assertTrue($service->resolve($instance->fresh())['reduce_redundant_reception_messages']);
        $this->actingAs($admin)->put($url, $payload + ['reduce_redundant_reception_messages' => '0'])->assertRedirect('/settings/whatsapp-instances');
        $this->assertFalse($service->resolve($instance->fresh())['reduce_redundant_reception_messages']);
    }

    public function test_it_stores_selected_message_template_profile_in_settings(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->post('/settings/whatsapp-instances', [
                'name' => 'WhatsApp Principal',
                'provider' => 'evolution_go',
                'instance_key' => 'principal',
                'base_url' => 'https://evolution.example.test',
                'api_key' => 'plain-secret',
                'phone_number' => '5511999999999',
                'status' => 'pending',
                'is_active' => '1',
                'message_template_profile' => 'school',
            ])->assertRedirect('/settings/whatsapp-instances');

        $instance = WhatsappInstance::query()->firstOrFail();

        $this->assertSame('school', $instance->settings['message_template_profile']);
    }

    public function test_it_stores_internal_service_settings_in_instance_configuration(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->post('/settings/whatsapp-instances', [
                'name' => 'WhatsApp Interno',
                'provider' => 'evolution_go',
                'instance_key' => 'interno',
                'base_url' => 'https://evolution.example.test',
                'api_key' => 'plain-secret',
                'phone_number' => '5511999999999',
                'status' => 'pending',
                'is_active' => '1',
                'internal_service_enabled' => '1',
                'internal_service_audience_prompt' => 'Voce e interno ou externo?',
                'internal_service_registration_prompt' => 'Informe sua matricula.',
                'internal_service_invalid_registration_message' => 'Matricula invalida.',
                'internal_service_menu_intro' => 'Escolha o setor interno:',
                'internal_service_confirmation_message' => 'Interno enviado para {department}.',
            ])->assertRedirect('/settings/whatsapp-instances');

        $instance = WhatsappInstance::query()->firstOrFail();

        $this->assertTrue($instance->settings['internal_service_enabled']);
        $this->assertSame('Voce e interno ou externo?', $instance->settings['internal_service_audience_prompt']);
        $this->assertSame('Informe sua matricula.', $instance->settings['internal_service_registration_prompt']);
        $this->assertSame('Escolha o setor interno:', $instance->settings['internal_service_menu_intro']);
    }

    public function test_it_stores_ai_summary_settings_in_instance_configuration(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->post('/settings/whatsapp-instances', [
                'name' => 'WhatsApp IA',
                'provider' => 'evolution_go',
                'instance_key' => 'ia',
                'base_url' => 'https://evolution.example.test',
                'api_key' => 'plain-secret',
                'phone_number' => '5511999999999',
                'status' => 'pending',
                'is_active' => '1',
                'ai_summary_enabled' => '1',
                'ai_summary_trigger' => 'on_transfer',
                'ai_summary_model' => 'gpt-5-nano',
                'ai_base_url' => 'https://api.openai.com/v1',
                'ai_api_key' => 'instance-openai-secret',
            ])->assertRedirect('/settings/whatsapp-instances');

        $instance = WhatsappInstance::query()->firstOrFail();

        $this->assertTrue($instance->settings['ai_summary_enabled']);
        $this->assertSame('on_transfer', $instance->settings['ai_summary_trigger']);
        $this->assertSame('gpt-5-nano', $instance->settings['ai_summary_model']);
        $this->assertSame('https://api.openai.com/v1', $instance->ai_base_url);
        $this->assertSame('instance-openai-secret', $instance->ai_api_key);
    }

    public function test_it_runs_a_real_instance_test_and_marks_it_connected(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'WhatsApp Secretaria',
            'provider' => 'evolution_go',
            'instance_key' => 'secretaria',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret-key',
            'status' => 'pending',
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        Http::fake([
            'https://evolution.example.test/instance/connectionState/secretaria' => Http::response([
                'instance' => [
                    'instanceName' => 'secretaria',
                    'state' => 'open',
                ],
            ], 200),
        ]);

        $this->actingAs($user)
            ->post("/settings/whatsapp-instances/{$instance->id}/test")
            ->assertRedirect('/settings/whatsapp-instances')
            ->assertSessionHas('success');

        $this->assertSame('connected', $instance->refresh()->status);
    }

    public function test_it_marks_instance_as_error_when_provider_test_fails(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'WhatsApp Secretaria',
            'provider' => 'evolution_go',
            'instance_key' => 'secretaria',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret-key',
            'status' => 'pending',
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        Http::fake([
            'https://evolution.example.test/instance/connectionState/secretaria' => Http::response([
                'message' => 'Not Found',
            ], 404),
            'https://evolution.example.test/instance/fetchInstances' => Http::response([
                'instances' => [],
            ], 200),
        ]);

        $this->actingAs($user)
            ->post("/settings/whatsapp-instances/{$instance->id}/test")
            ->assertRedirect('/settings/whatsapp-instances')
            ->assertSessionHas('error');

        $this->assertSame('error', $instance->refresh()->status);
    }

    public function test_it_stores_cloud_api_settings_in_instance_configuration(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->post('/settings/whatsapp-instances', [
                'name' => 'WhatsApp Cloud',
                'provider' => 'whatsapp_cloud_api',
                'instance_key' => 'cloud-main',
                'base_url' => 'https://graph.facebook.com',
                'api_key' => '',
                'phone_number' => '5511999999999',
                'status' => 'pending',
                'is_active' => '1',
                'cloud_api_access_token' => 'cloud-access-token',
                'cloud_api_phone_number_id' => '1234567890',
                'cloud_api_business_account_id' => '987654321',
                'cloud_api_verify_token' => 'verify-token',
                'cloud_api_app_secret' => 'cloud-app-secret',
                'cloud_api_webhook_url' => 'https://etec.test/webhooks/whatsapp-cloud-api',
                'cloud_api_version' => 'v23.0',
            ])->assertRedirect('/settings/whatsapp-instances');

        $instance = WhatsappInstance::query()->firstOrFail();

        $this->assertSame('whatsapp_cloud_api', $instance->provider);
        $this->assertSame('cloud-access-token', $instance->cloudApiAccessToken());
        $this->assertSame('1234567890', $instance->cloudApiPhoneNumberId());
        $this->assertSame('987654321', $instance->cloudApiBusinessAccountId());
        $this->assertSame('verify-token', $instance->cloudApiVerifyToken());
        $this->assertSame('cloud-app-secret', $instance->cloudApiAppSecret());
        $this->assertSame('https://etec.test/webhooks/whatsapp-cloud-api', $instance->cloudApiWebhookUrl());
        $this->assertSame('v23.0', $instance->cloudApiVersion());

        $rawSettings = DB::table('whatsapp_instances')->where('id', $instance->id)->value('settings');
        $this->assertIsString($rawSettings);
        $this->assertStringNotContainsString('cloud-access-token', $rawSettings);
        $this->assertStringNotContainsString('cloud-app-secret', $rawSettings);
    }

    public function test_it_requires_cloud_api_app_secret_when_creating_a_cloud_instance(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->from('/settings/whatsapp-instances/create')
            ->post('/settings/whatsapp-instances', [
                'name' => 'WhatsApp Cloud',
                'provider' => 'whatsapp_cloud_api',
                'instance_key' => 'cloud-main',
                'base_url' => 'https://graph.facebook.com',
                'api_key' => '',
                'phone_number' => '5511999999999',
                'status' => 'pending',
                'is_active' => '1',
                'cloud_api_access_token' => 'cloud-access-token',
                'cloud_api_phone_number_id' => '1234567890',
                'cloud_api_business_account_id' => '987654321',
                'cloud_api_verify_token' => 'verify-token',
                'cloud_api_app_secret' => '',
                'cloud_api_webhook_url' => 'https://etec.test/webhooks/whatsapp-cloud-api',
                'cloud_api_version' => 'v23.0',
            ])
            ->assertRedirect('/settings/whatsapp-instances/create')
            ->assertSessionHasErrors('cloud_api_app_secret');
    }

    public function test_it_runs_a_real_cloud_api_instance_test_and_marks_it_connected(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'WhatsApp Cloud',
            'provider' => 'whatsapp_cloud_api',
            'instance_key' => 'cloud-main',
            'base_url' => 'https://graph.facebook.com',
            'api_key' => '',
            'status' => 'pending',
            'is_active' => true,
            'settings' => [
                'cloud_api_access_token' => 'cloud-access-token',
                'cloud_api_phone_number_id' => '1234567890',
                'cloud_api_version' => 'v23.0',
            ],
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        Http::fake([
            'https://graph.facebook.com/v23.0/1234567890*' => Http::response([
                'id' => '1234567890',
                'display_phone_number' => '5511999999999',
                'verified_name' => 'Portal Escolar',
            ], 200),
        ]);

        $this->actingAs($user)
            ->post("/settings/whatsapp-instances/{$instance->id}/test")
            ->assertRedirect('/settings/whatsapp-instances')
            ->assertSessionHas('success');

        $instance->refresh();
        $this->assertSame('connected', $instance->status);
        $this->assertSame('success', $instance->settings['cloud_api_last_test_status'] ?? null);
    }

    public function test_manager_can_access_whatsapp_instance_settings(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'WhatsApp Secretaria',
            'provider' => 'evolution_go',
            'instance_key' => 'secretaria',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret-key',
            'status' => 'pending',
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_MANAGER,
        ]);

        $this->actingAs($user)
            ->get('/settings/whatsapp-instances')
            ->assertOk()
            ->assertSee('WhatsApp Secretaria')
            ->assertSee('Adicionar canal por QR Code')
            ->assertSee('Gerar QR Code');

        $this->actingAs($user)
            ->get("/settings/whatsapp-instances/{$instance->id}/edit")
            ->assertOk()
            ->assertSee('WhatsApp Secretaria')
            ->assertSee('IA');
    }

    public function test_attendant_cannot_access_whatsapp_instance_settings(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'WhatsApp Secretaria',
            'provider' => 'evolution_go',
            'instance_key' => 'secretaria',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret-key',
            'status' => 'pending',
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $this->actingAs($user)
            ->get('/settings/whatsapp-instances')
            ->assertForbidden();

        $this->actingAs($user)
            ->get("/settings/whatsapp-instances/{$instance->id}/edit")
            ->assertForbidden();
    }

    public function test_it_sends_a_test_portal_notification_to_the_current_user(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'WhatsApp Secretaria',
            'provider' => 'evolution_go',
            'instance_key' => 'secretaria',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret-key',
            'status' => 'connected',
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->post("/settings/whatsapp-instances/{$instance->id}/test-portal-notification")
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $user->id,
            'notifiable_type' => User::class,
            'type' => PortalAlertNotification::class,
        ]);
    }

    public function test_it_sends_a_test_transfer_notification_via_whatsapp(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'WhatsApp Secretaria',
            'provider' => 'evolution_go',
            'instance_key' => 'secretaria',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret-key',
            'status' => 'connected',
            'is_active' => true,
            'settings' => [
                'customer_department_transfer_notification_enabled' => true,
                'customer_department_transfer_notification_message' => 'Seu atendimento foi encaminhado para {department}.',
            ],
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/secretaria' => Http::response([
                'key' => ['id' => 'test-transfer-001'],
            ]),
        ]);

        $this->actingAs($user)
            ->post("/settings/whatsapp-instances/{$instance->id}/test-transfer-notification", [
                'test_notification_phone' => '11999999999',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        Http::assertSent(function ($request) {
            return $request->url() === 'https://evolution.example.test/message/sendText/secretaria'
                && $request['number'] === '5511999999999'
                && str_contains((string) $request['text'], 'Seu atendimento foi encaminhado para Secretaria.');
        });
    }

    public function test_it_tests_openai_connection_with_instance_model_settings(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'WhatsApp IA',
            'provider' => 'evolution_go',
            'instance_key' => 'whatsapp-ia',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret-key',
            'status' => 'connected',
            'is_active' => true,
            'settings' => [
                'ai_summary_enabled' => true,
                'ai_summary_trigger' => 'on_transfer',
                'ai_summary_model' => 'gpt-5-nano',
            ],
            'ai_base_url' => 'https://instance-openai.example/v1',
            'ai_api_key' => 'instance-secret-key',
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        Http::fake([
            'https://instance-openai.example/v1/responses' => Http::response([
                'model' => 'gpt-5-nano',
                'output_text' => 'ok',
            ]),
        ]);

        $this->actingAs($user)
            ->post("/settings/whatsapp-instances/{$instance->id}/test-ai-summary")
            ->assertRedirect()
            ->assertSessionHas('success');

        Http::assertSent(function ($request) {
            return $request->url() === 'https://instance-openai.example/v1/responses'
                && $request->hasHeader('Authorization', 'Bearer instance-secret-key')
                && $request['model'] === 'gpt-5-nano';
        });

        $instance->refresh();
        $this->assertSame('success', $instance->settings['ai_last_test_status'] ?? null);
        $this->assertNotEmpty($instance->settings['ai_last_test_at'] ?? null);
        $this->assertDatabaseHas('api_usage_logs', [
            'organization_id' => $organization->id,
            'feature' => 'ai_summary_test',
            'model' => 'gpt-5-nano',
        ]);
    }

    public function test_it_can_test_openai_connection_via_json_without_page_reload(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'WhatsApp IA',
            'provider' => 'evolution_go',
            'instance_key' => 'whatsapp-ia-json',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret-key',
            'status' => 'connected',
            'is_active' => true,
            'settings' => [
                'ai_summary_enabled' => true,
                'ai_summary_trigger' => 'on_transfer',
                'ai_summary_model' => 'gpt-5-nano',
            ],
            'ai_base_url' => 'https://instance-openai.example/v1',
            'ai_api_key' => 'instance-secret-key',
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        Http::fake([
            'https://instance-openai.example/v1/responses' => Http::response([
                'model' => 'gpt-5-nano',
                'output_text' => 'ok',
            ]),
        ]);

        $this->actingAs($user)
            ->postJson("/settings/whatsapp-instances/{$instance->id}/test-ai-summary")
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'model' => 'gpt-5-nano',
                'credential_source' => 'instance',
            ]);
    }
}
