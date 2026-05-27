<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Models\ApiUsageLog;
use App\Notifications\PortalAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            ->assertSee('WhatsApp Secretaria');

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
