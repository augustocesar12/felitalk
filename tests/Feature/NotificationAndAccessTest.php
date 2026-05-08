<?php

namespace Tests\Feature;

use App\Mail\AttendantWelcomeMail;
use App\Mail\DepartmentInternalConversationMail;
use App\Mail\PasswordResetMail;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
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

        Mail::assertSent(AttendantWelcomeMail::class, function (AttendantWelcomeMail $mail) {
            return $mail->hasTo('novo.atendente@example.test')
                && str_contains($mail->setupUrl, '/reset-password/');
        });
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

        Mail::assertSent(PasswordResetMail::class, function (PasswordResetMail $mail) {
            return $mail->hasTo('usuario@example.test')
                && str_contains($mail->resetUrl, '/reset-password/');
        });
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
            ->assertSee('Notificacoes')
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

        Mail::assertSent(DepartmentInternalConversationMail::class, function (DepartmentInternalConversationMail $mail) {
            return $mail->hasTo('rh@example.test')
                && str_contains($mail->headline, 'Nova solicitacao interna');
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

        $user->notify(new \App\Notifications\PortalAlertNotification(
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
}
