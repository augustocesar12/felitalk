<?php

namespace Tests\Feature;

use App\Mail\RenderedTemplateMail;
use App\Models\Department;
use App\Models\MessageTemplate;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Notifications\PortalAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class NotificationAndAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_stores_brevo_settings_in_whatsapp_instance(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->post('/settings/whatsapp-instances', [
                'name' => 'Instancia Principal',
                'provider' => 'evolution_go',
                'instance_key' => 'principal',
                'base_url' => 'https://evolution.example.test',
                'api_key' => 'plain-secret',
                'status' => 'pending',
                'is_active' => '1',
                'mail_notifications_enabled' => '1',
                'mail_from_name' => 'Portal Escolar',
                'mail_from_address' => 'no-reply@example.test',
                'mail_host' => 'smtp-relay.brevo.com',
                'mail_port' => '587',
                'mail_scheme' => 'smtp',
                'mail_username' => 'brevo-user',
                'mail_password' => 'brevo-pass',
                'mail_api_url' => 'https://api.brevo.com/v3/smtp/email',
            ])
            ->assertRedirect('/settings/whatsapp-instances');

        $instance = WhatsappInstance::query()->firstOrFail();

        $this->assertTrue($instance->mail_notifications_enabled);
        $this->assertSame('Portal Escolar', $instance->mail_from_name);
        $this->assertSame('no-reply@example.test', $instance->mail_from_address);
        $this->assertSame('smtp-relay.brevo.com', $instance->mail_host);
        $this->assertSame(587, $instance->mail_port);
        $this->assertSame('smtp', $instance->mail_scheme);
        $this->assertSame('brevo-user', $instance->mail_username);
        $this->assertSame('brevo-pass', $instance->mail_password);
        $this->assertSame('https://api.brevo.com/v3/smtp/email', $instance->mail_api_url);
    }

    public function test_it_can_send_test_email_using_brevo_api(): void
    {
        Http::fake([
            'https://api.brevo.com/*' => Http::response(['messageId' => 'abc123'], 201),
        ]);

        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'email' => 'admin@example.test',
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Instancia API',
            'provider' => 'evolution_go',
            'instance_key' => 'api',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'plain-secret',
            'status' => 'pending',
            'is_active' => true,
            'mail_notifications_enabled' => true,
            'mail_transport' => 'api',
            'mail_from_name' => 'Portal Escolar',
            'mail_from_address' => 'no-reply@example.test',
            'mail_api_key' => 'brevo-api-key',
            'mail_api_url' => 'https://api.brevo.com/v3/smtp/email',
        ]);

        $this->actingAs($user)
            ->post("/settings/whatsapp-instances/{$instance->id}/test-email", [
                'test_email_recipient' => 'destino@example.test',
            ])
            ->assertSessionHas('success');

        Http::assertSent(function ($request) {
            return $request->url() === 'https://api.brevo.com/v3/smtp/email'
                && $request->hasHeader('api-key', 'brevo-api-key')
                && $request['to'][0]['email'] === 'destino@example.test';
        });
    }

    public function test_creating_attendant_sends_welcome_email(): void
    {
        Mail::fake();

        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Secretaria',
            'slug' => 'secretaria',
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->post('/settings/attendants', [
                'name' => 'Novo Atendente',
                'email' => 'novo.atendente@example.test',
                'phone' => '5511999999999',
                'password' => 'senha123',
                'role' => User::ROLE_ATTENDANT,
                'is_active' => '1',
                'memberships' => [
                    $department->id => [
                        'enabled' => '1',
                        'role' => 'attendant',
                        'hierarchy_level' => '100',
                        'can_view_descendant_histories' => '0',
                    ],
                ],
            ])
            ->assertRedirect('/settings/attendants');

        Mail::assertSent(RenderedTemplateMail::class, function (RenderedTemplateMail $mail) {
            return $mail->hasTo('novo.atendente@example.test')
                && str_contains($mail->templateHtml, '/reset-password/');
        });
    }

    public function test_creating_attendant_shows_warning_when_fallback_mailer_does_not_deliver(): void
    {
        Mail::fake();

        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Secretaria',
            'slug' => 'secretaria',
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)
            ->post('/settings/attendants', [
                'name' => 'Novo Atendente',
                'email' => 'novo2.atendente@example.test',
                'phone' => '5511999999999',
                'password' => 'senha123',
                'role' => User::ROLE_ATTENDANT,
                'is_active' => '1',
                'memberships' => [
                    $department->id => [
                        'enabled' => '1',
                        'role' => 'attendant',
                        'hierarchy_level' => '100',
                        'can_view_descendant_histories' => '0',
                    ],
                ],
            ]);

        $response
            ->assertRedirect('/settings/attendants')
            ->assertSessionHas('success', fn (string $message) => str_contains($message, 'nao foi entregue'));
    }

    public function test_it_can_resend_attendant_welcome_email_from_edit_screen(): void
    {
        Mail::fake();

        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $attendant = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
            'email' => 'reenvio.atendente@example.test',
        ]);

        $this->actingAs($admin)
            ->post("/settings/attendants/{$attendant->id}/resend-welcome")
            ->assertRedirect("/settings/attendants/{$attendant->id}/edit")
            ->assertSessionHas('success');

        Mail::assertSent(RenderedTemplateMail::class, function (RenderedTemplateMail $mail) {
            return $mail->hasTo('reenvio.atendente@example.test')
                && str_contains($mail->templateHtml, '/reset-password/');
        });
    }

    public function test_resend_uses_platform_brevo_when_tenant_has_no_mail_instance(): void
    {
        Mail::fake();
        Http::fake(['https://api.brevo.com/*' => Http::response(['messageId' => 'welcome123'], 201)]);
        config()->set('services.brevo.api_key', 'test-platform-key');
        config()->set('services.brevo.api_url', 'https://api.brevo.com/v3/smtp/email');
        config()->set('services.brevo.from_address', 'no-reply@example.test');
        config()->set('services.brevo.from_name', 'FeliTalk');

        $organization = Organization::query()->create([
            'name' => 'Empresa Sem Mailer',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);
        $admin = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN]);
        $attendant = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
            'email' => 'atendente@example.test',
        ]);

        $this->actingAs($admin)
            ->post("/settings/attendants/{$attendant->id}/resend-welcome")
            ->assertRedirect("/settings/attendants/{$attendant->id}/edit")
            ->assertSessionHas('success', fn (string $message) => str_contains($message, 'reenviado com sucesso'));

        Http::assertSent(fn ($request) => $request->url() === 'https://api.brevo.com/v3/smtp/email'
            && $request['to'][0]['email'] === 'atendente@example.test'
            && str_contains($request['htmlContent'], '/reset-password/'));
        Mail::assertNothingSent();
    }

    public function test_user_can_request_password_reset_email(): void
    {
        Mail::fake();

        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
            'email' => 'usuario@example.test',
            'is_active' => true,
        ]);

        $this->post('/forgot-password', [
            'email' => 'usuario@example.test',
        ])->assertSessionHas('success');

        Mail::assertSent(RenderedTemplateMail::class, function (RenderedTemplateMail $mail) {
            return $mail->hasTo('usuario@example.test')
                && str_contains($mail->templateHtml, '/reset-password/');
        });
    }

    public function test_password_reset_uses_configured_brevo_api_even_when_whatsapp_instance_is_inactive(): void
    {
        Http::fake([
            'https://api.brevo.com/*' => Http::response(['messageId' => 'reset123'], 201),
        ]);

        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
            'email' => 'usuario@example.test',
            'is_active' => true,
        ]);

        WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Instancia de Email',
            'provider' => 'evolution_go',
            'instance_key' => 'email',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'plain-secret',
            'status' => 'disconnected',
            'is_active' => false,
            'mail_notifications_enabled' => true,
            'mail_transport' => 'api',
            'mail_from_name' => 'Portal Escolar',
            'mail_from_address' => 'no-reply@example.test',
            'mail_api_key' => 'brevo-api-key',
            'mail_api_url' => 'https://api.brevo.com/v3/smtp/email',
        ]);

        $this->post('/forgot-password', [
            'email' => 'usuario@example.test',
        ])->assertSessionHas('success');

        Http::assertSent(function ($request) {
            return $request->url() === 'https://api.brevo.com/v3/smtp/email'
                && $request->hasHeader('api-key', 'brevo-api-key')
                && $request['to'][0]['email'] === 'usuario@example.test'
                && str_contains($request['htmlContent'], '/reset-password/');
        });
    }

    public function test_password_reset_uses_custom_message_template_when_available(): void
    {
        Http::fake([
            'https://api.brevo.com/*' => Http::response(['messageId' => 'reset123'], 201),
        ]);

        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
            'name' => 'Maria Usuario',
            'email' => 'maria@example.test',
            'is_active' => true,
        ]);

        WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Instancia de Email',
            'provider' => 'evolution_go',
            'instance_key' => 'email-template',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'plain-secret',
            'status' => 'connected',
            'is_active' => true,
            'mail_notifications_enabled' => true,
            'mail_transport' => 'api',
            'mail_from_name' => 'Portal Escolar',
            'mail_from_address' => 'no-reply@example.test',
            'mail_api_key' => 'brevo-api-key',
            'mail_api_url' => 'https://api.brevo.com/v3/smtp/email',
        ]);

        MessageTemplate::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Reset customizado',
            'system_key' => 'email.password_reset',
            'channel' => MessageTemplate::CHANNEL_EMAIL,
            'category' => 'Acesso',
            'subject' => 'Senha de {{user_name}}',
            'body' => '<p>Reset exclusivo para {{user_name}}: {{reset_url}}</p>',
            'is_active' => true,
        ]);

        $this->post('/forgot-password', [
            'email' => 'maria@example.test',
        ])->assertSessionHas('success');

        Http::assertSent(function ($request) {
            return $request['subject'] === 'Senha de Maria Usuario'
                && str_contains($request['htmlContent'], 'Reset exclusivo para Maria Usuario')
                && str_contains($request['htmlContent'], '/reset-password/');
        });

        $this->assertDatabaseHas('message_template_usages', [
            'channel' => MessageTemplate::CHANNEL_EMAIL,
            'purpose' => 'email.password_reset',
        ]);
    }

    public function test_department_manager_can_create_department_scoped_manual_template(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Secretaria',
            'slug' => 'secretaria',
            'is_active' => true,
        ]);

        $department->users()->attach($manager->id, [
            'organization_id' => $organization->id,
            'role' => 'manager',
            'is_active' => true,
        ]);

        $this->actingAs($manager)
            ->post('/settings/message-templates', [
                'name' => 'Boas-vindas Secretaria',
                'channel' => MessageTemplate::CHANNEL_WHATSAPP,
                'department_id' => $department->id,
                'category' => 'Secretaria',
                'body' => 'Ola {{contact_first_name}}',
                'is_active' => '1',
            ])
            ->assertRedirect('/settings/message-templates');

        $this->assertDatabaseHas('message_templates', [
            'organization_id' => $organization->id,
            'department_id' => $department->id,
            'name' => 'Boas-vindas Secretaria',
            'channel' => MessageTemplate::CHANNEL_WHATSAPP,
        ]);
    }

    public function test_notification_dropdown_shows_recent_items_after_internal_request(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $requester = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $recipient = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_RESPONSIBLE,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'RH',
            'slug' => 'rh',
            'is_active' => true,
            'is_internal_entry' => true,
        ]);

        $department->users()->attach($recipient->id, [
            'organization_id' => $organization->id,
            'role' => 'responsible',
            'is_active' => true,
        ]);

        $this->actingAs($requester)
            ->post('/internal-requests', [
                'request_type' => 'request',
                'department_id' => $department->id,
                'subject' => 'Declaracao funcional',
                'priority' => 'normal',
                'body' => 'Preciso de uma declaracao.',
            ])
            ->assertRedirect();

        $this->actingAs($recipient)
            ->get('/conversations')
            ->assertOk()
            ->assertSee('id="portalNotificationsButton"', false)
            ->assertSee('Notificações')
            ->assertSee('Nova solicitacao interna');
    }

    public function test_internal_request_sends_email_to_department_notification_address(): void
    {
        Mail::fake();

        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $requester = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'RH',
            'slug' => 'rh',
            'is_active' => true,
            'is_internal_entry' => true,
            'notification_email' => 'rh@example.test',
        ]);

        $this->actingAs($requester)
            ->post('/internal-requests', [
                'request_type' => 'request',
                'department_id' => $department->id,
                'subject' => 'Declaracao funcional',
                'priority' => 'normal',
                'body' => 'Preciso de uma declaracao para o banco.',
            ])
            ->assertRedirect();

        Mail::assertSent(RenderedTemplateMail::class, function (RenderedTemplateMail $mail) {
            return $mail->hasTo('rh@example.test')
                && str_contains($mail->templateHtml, 'Nova solicitacao interna');
        });
    }

    public function test_notifications_page_uses_sweetalert_confirmation_for_mark_all_read(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $user->notify(new PortalAlertNotification(
            title: 'Aviso de teste',
            message: 'Mensagem de teste',
            url: route('conversations.index'),
        ));

        $this->actingAs($user)
            ->get('/notifications')
            ->assertOk()
            ->assertSee('data-swal-confirm', false)
            ->assertSee('Marcar tudo como lido');
    }

    public function test_notifications_poll_returns_recent_and_new_notifications(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $user->notify(new PortalAlertNotification(
            title: 'Novo atendimento',
            message: 'Um novo atendimento chegou para seu setor.',
            url: route('conversations.index'),
        ));

        $response = $this->actingAs($user)
            ->getJson('/notifications/poll?since='.urlencode(now()->subMinute()->toDateTimeString()));

        $response->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('new_notifications.0.title', 'Novo atendimento')
            ->assertJsonPath('recent_notifications.0.title', 'Novo atendimento');
    }
}
