<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Notifications\VerifyEmailViaBrevo;
use App\Services\WhatsApp\EvolutionGoProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class CompanyOnboardingTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_registration_creates_isolated_tenant_and_unverified_admin(): void
    {
        Notification::fake();

        $response = $this->post(route('register.store'), [
            'organization_name' => 'Empresa Exemplo',
            'name' => 'Maria Administradora',
            'email' => 'maria@empresa.test',
            'password' => 'SenhaForte123',
            'password_confirmation' => 'SenhaForte123',
            'terms' => '1',
        ]);

        $response->assertRedirect(route('verification.notice'));
        $organization = Organization::query()->where('name', 'Empresa Exemplo')->firstOrFail();
        $user = User::query()->where('email', 'maria@empresa.test')->firstOrFail();

        $this->assertSame($organization->id, $user->organization_id);
        $this->assertSame('pending_activation', $organization->licensing_status);
        $this->assertNotNull($organization->licensing_external_id);
        $this->assertFalse($organization->isCommerciallyAuthorized());
        $this->assertSame(User::ROLE_ADMIN, $user->role);
        $this->assertNull($user->email_verified_at);
        Notification::assertSentTo($user, VerifyEmailViaBrevo::class);
        $this->assertDatabaseHas('departments', [
            'organization_id' => $organization->id,
            'slug' => 'atendimento',
            'is_default' => true,
        ]);
    }

    public function test_email_verification_is_sent_by_the_platform_brevo_key(): void
    {
        config()->set('services.brevo.api_key', 'platform-brevo-key');
        config()->set('services.brevo.api_url', 'https://api.brevo.test/v3/smtp/email');
        config()->set('services.brevo.from_address', 'contato@felitalk.test');
        config()->set('services.brevo.from_name', 'FeliTalk');

        Http::fake([
            'https://api.brevo.test/*' => Http::response(['messageId' => 'verification-123'], 201),
        ]);

        $organization = Organization::query()->create([
            'name' => 'Tenant Brevo',
            'plan' => Organization::PLAN_ESSENTIAL,
            'is_active' => true,
        ]);
        $user = User::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Nova Cliente',
            'email' => 'cliente@tenant.test',
            'password' => 'SenhaForte123',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $user->sendEmailVerificationNotification();

        Http::assertSent(function ($request) {
            return $request->url() === 'https://api.brevo.test/v3/smtp/email'
                && $request->hasHeader('api-key', 'platform-brevo-key')
                && $request['sender']['email'] === 'contato@felitalk.test'
                && $request['to'][0]['email'] === 'cliente@tenant.test'
                && str_contains($request['htmlContent'], '/email/verify/')
                && str_contains($request['htmlContent'], 'signature=');
        });
    }

    public function test_registration_survives_a_temporary_brevo_failure_and_allows_resend(): void
    {
        config()->set('services.brevo.api_key', 'platform-brevo-key');
        config()->set('services.brevo.api_url', 'https://api.brevo.test/v3/smtp/email');
        config()->set('services.brevo.from_address', 'contato@felitalk.test');

        Http::fake([
            'https://api.brevo.test/*' => Http::response(['message' => 'temporarily unavailable'], 503),
        ]);

        $response = $this->post(route('register.store'), [
            'organization_name' => 'Empresa com Falha Temporaria',
            'name' => 'Administradora',
            'email' => 'falha-temporaria@empresa.test',
            'password' => 'SenhaForte123',
            'password_confirmation' => 'SenhaForte123',
            'terms' => '1',
        ]);

        $response->assertRedirect(route('verification.notice'))
            ->assertSessionHas('email_delivery_error', true);
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', ['email' => 'falha-temporaria@empresa.test']);
    }

    public function test_password_reset_prefers_the_platform_brevo_key_without_whatsapp_instance(): void
    {
        config()->set('services.brevo.api_key', 'platform-brevo-key');
        config()->set('services.brevo.api_url', 'https://api.brevo.test/v3/smtp/email');
        config()->set('services.brevo.from_address', 'contato@felitalk.test');
        config()->set('services.brevo.from_name', 'FeliTalk');

        Http::fake([
            'https://api.brevo.test/*' => Http::response(['messageId' => 'reset-123'], 201),
        ]);

        $organization = Organization::query()->create([
            'name' => 'Tenant sem WhatsApp',
            'plan' => Organization::PLAN_ESSENTIAL,
            'is_active' => true,
        ]);
        User::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Cliente sem Instancia',
            'email' => 'sem-instancia@tenant.test',
            'password' => 'SenhaForte123',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->post(route('password.email'), [
            'email' => 'sem-instancia@tenant.test',
        ])->assertSessionHas('success');

        Http::assertSent(function ($request) {
            return $request->hasHeader('api-key', 'platform-brevo-key')
                && $request['to'][0]['email'] === 'sem-instancia@tenant.test'
                && str_contains($request['htmlContent'], '/reset-password/');
        });
    }

    public function test_verified_admin_can_provision_evolution_go_without_sending_credentials_from_browser(): void
    {
        config()->set('services.evolution_go.base_url', 'http://evolution-go.test:4000');
        config()->set('services.evolution_go.global_api_key', 'global-secret');

        Http::fake([
            'http://evolution-go.test:4000/instance/create' => Http::response([
                'data' => ['id' => 'remote-instance-123', 'token' => 'instance-secret'],
            ]),
            'http://evolution-go.test:4000/instance/connect' => Http::response([
                'message' => 'success',
            ]),
            'http://evolution-go.test:4000/instance/pair' => Http::response([
                'data' => ['PairingCode' => '1234-5678'],
            ]),
        ]);

        $organization = Organization::query()->create([
            'name' => 'Tenant A',
            'plan' => Organization::PLAN_ESSENTIAL,
            'is_active' => true,
        ]);
        $admin = User::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Admin',
            'email' => 'admin@tenant.test',
            'password' => 'SenhaForte123',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);
        $admin->forceFill(['email_verified_at' => now()])->save();

        $response = $this->actingAs($admin)->postJson(route('onboarding.whatsapp.connect'), [
            'mode' => 'pairing_code',
            'phone' => '(11) 99999-9999',
        ]);

        $response->assertOk()
            ->assertJsonPath('status', 'awaiting_pairing')
            ->assertJsonPath('pairing_code', '1234-5678')
            ->assertJsonMissing(['api_key', 'global_api_key', 'instance_token']);

        $instance = WhatsappInstance::query()->firstOrFail();
        $this->assertSame($organization->id, $instance->organization_id);
        $this->assertSame('remote-instance-123', $instance->remote_instance_id);
        $this->assertSame('5511999999999', $instance->phone_number);
        $this->assertSame('evolution_go_native', $instance->settings['driver']);

        Http::assertSent(fn ($request) => $request->url() === 'http://evolution-go.test:4000/instance/create'
            && $request->hasHeader('apikey', 'global-secret'));
        Http::assertSent(fn ($request) => $request->url() === 'http://evolution-go.test:4000/instance/connect'
            && $request->hasHeader('apikey', 'instance-secret')
            && $request->hasHeader('instanceId', 'remote-instance-123'));
        Http::assertSent(fn ($request) => $request->url() === 'http://evolution-go.test:4000/instance/pair'
            && $request['phone'] === '5511999999999');
    }

    public function test_evolution_go_qr_accepts_capitalized_native_fields(): void
    {
        config()->set('services.evolution_go.base_url', 'http://evolution-go.test:4000');

        Http::fake([
            'http://evolution-go.test:4000/instance/qr' => Http::response([
                'message' => 'success',
                'data' => [
                    'Qrcode' => 'iVBORw0KGgoAAAANSUhEUg',
                    'Code' => '2@raw-qr-content',
                ],
            ]),
        ]);

        $instance = new WhatsappInstance([
            'remote_instance_id' => 'remote-instance-123',
            'api_key' => 'instance-secret',
        ]);

        $pairing = app(EvolutionGoProvisioningService::class)->qrCode($instance);

        $this->assertSame('data:image/png;base64,iVBORw0KGgoAAAANSUhEUg', $pairing['qr_code']);
        $this->assertArrayNotHasKey('pairing_code', $pairing);
    }

    public function test_evolution_go_status_accepts_capitalized_native_fields(): void
    {
        config()->set('services.evolution_go.base_url', 'http://evolution-go.test:4000');

        Http::fake([
            'http://evolution-go.test:4000/instance/status' => Http::response([
                'message' => 'success',
                'data' => ['Connected' => true, 'LoggedIn' => true, 'Name' => 'Empresa'],
            ]),
        ]);

        $instance = new WhatsappInstance([
            'remote_instance_id' => 'remote-instance-123',
            'api_key' => 'instance-secret',
        ]);

        $status = app(EvolutionGoProvisioningService::class)->status($instance);

        $this->assertTrue($status['connected']);
        Http::assertSent(fn ($request) => $request->hasHeader('apikey', 'instance-secret')
            && $request->hasHeader('instanceId', 'remote-instance-123'));
    }

    public function test_central_reconciles_connected_instance_before_showing_whatsapp_onboarding(): void
    {
        config()->set('services.evolution_go.base_url', 'http://evolution-go.test:4000');

        Http::fake([
            'http://evolution-go.test:4000/instance/status' => Http::response([
                'message' => 'success',
                'data' => ['Connected' => true, 'LoggedIn' => true],
            ]),
        ]);

        $organization = Organization::query()->create([
            'name' => 'Tenant conectado',
            'plan' => Organization::PLAN_ESSENTIAL,
            'is_active' => true,
        ]);
        $admin = User::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Admin',
            'email' => 'admin-conectado@tenant.test',
            'password' => 'SenhaForte123',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);
        $admin->forceFill(['email_verified_at' => now()])->save();
        Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Atendimento',
            'slug' => 'atendimento',
            'is_default' => true,
            'is_active' => true,
        ]);
        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'WhatsApp principal',
            'provider' => 'evolution_go',
            'instance_key' => 'tenant-conectado',
            'remote_instance_id' => 'remote-connected-123',
            'base_url' => 'http://evolution-go.test:4000',
            'api_key' => 'instance-secret',
            'status' => 'awaiting_pairing',
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('conversations.index'))
            ->assertOk()
            ->assertSee('Central de atendimento')
            ->assertDontSee('Conecte o WhatsApp da empresa');

        $this->assertSame('connected', $instance->fresh()->status);
        $this->assertSame('completed', $organization->fresh()->settings['onboarding_status']);
    }
}
