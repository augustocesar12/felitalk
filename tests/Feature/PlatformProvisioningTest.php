<?php

namespace Tests\Feature;

use App\Jobs\RefreshErproLicense;
use App\Jobs\SendTenantActivationEmails;
use App\Mail\TenantActivatedMail;
use App\Mail\TenantAdminInvitationMail;
use App\Models\Department;
use App\Models\Organization;
use App\Models\OrganizationDomain;
use App\Models\OrganizationLicense;
use App\Models\PlatformRegistration;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Mail\PlatformBrevoMailService;
use App\Services\Onboarding\OnboardingManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlatformProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private string $privateKey;

    private string $appUuid;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $opensslConfig = base_path('vendor/phpseclib/phpseclib/phpseclib/openssl.cnf');
        $key = openssl_pkey_new(['config' => $opensslConfig, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey, null, ['config' => $opensslConfig]);
        $this->privateKey = $privateKey;
        config()->set('event_engine.erpro_provisioning_public_key', openssl_pkey_get_details($key)['key']);
        $this->appUuid = (string) Str::uuid();
    }

    public function test_application_registration_requires_valid_signature_and_encrypts_credentials(): void
    {
        $this->signedPost($this->applicationPayload())->assertOk()->assertJson(['success' => true, 'status' => 'registered']);
        $registration = PlatformRegistration::query()->sole();
        $this->assertSame('control-secret-'.str_repeat('x', 32), $registration->client_secret);
        $raw = DB::table('platform_registrations')->value('client_secret');
        $this->assertStringNotContainsString('control-secret', $raw);
    }

    public function test_invalid_signature_and_expired_timestamp_are_rejected(): void
    {
        $payload = $this->applicationPayload();
        $this->signedPost($payload, signature: 'invalid')->assertUnauthorized()->assertJsonPath('error_code', 'INVALID_SIGNATURE');
        $this->signedPost($payload, timestamp: now()->subMinutes(10)->timestamp)->assertUnauthorized()->assertJsonPath('error_code', 'INVALID_TIMESTAMP');
    }

    public function test_registration_replay_is_idempotent_and_mismatched_replay_is_rejected(): void
    {
        $eventId = (string) Str::uuid();
        $this->signedPost($this->applicationPayload(), $eventId)->assertOk();
        $this->signedPost($this->applicationPayload(), $eventId)->assertOk();
        $this->assertSame(1, PlatformRegistration::query()->count());
        $changed = $this->applicationPayload();
        $changed['credentials']['client_id'] = 'other-client';
        $this->signedPost($changed, $eventId)->assertConflict()->assertJsonPath('error_code', 'REPLAY_MISMATCH');
    }

    public function test_tenant_provisioning_creates_once_and_returns_stable_external_id(): void
    {
        $this->signedPost($this->applicationPayload())->assertOk();
        $first = $this->signedPost($this->tenantPayload('active'))->assertOk()->json('external_id');
        $second = $this->signedPost($this->tenantPayload('active'))->assertOk()->json('external_id');
        $this->assertSame($first, $second);
        $this->assertSame(1, Organization::query()->count());
        $this->assertDatabaseHas('organizations', ['licensing_external_id' => $first, 'provisioning_status' => 'provisioned', 'licensing_status' => 'licensed']);
        $organization = Organization::query()->sole();
        $this->assertSame('Cliente Provisionado', $organization->name);
        $this->assertSame('12.345.678/0001-90', $organization->document);
        $this->assertDatabaseHas('users', ['organization_id' => $organization->id, 'email' => 'admin@cliente.test', 'role' => User::ROLE_ADMIN]);
        $this->assertFalse((bool) User::query()->where('email', 'admin@cliente.test')->sole()->is_platform_admin);
        $this->assertDatabaseHas('organization_licenses', ['organization_id' => $organization->id, 'erpro_license_id' => 'license-10']);
        $this->assertDatabaseHas('organization_domains', ['organization_id' => $organization->id, 'domain' => 'cliente.felitalk.test', 'status' => 'pending_verification']);
        $this->assertTrue(data_get(OrganizationLicense::query()->sole()->snapshot, 'entitlements.whatsapp_meta'));
        Queue::assertPushed(SendTenantActivationEmails::class, 1);
        Queue::assertPushed(RefreshErproLicense::class, 2);
    }

    public function test_reprovision_does_not_replace_locally_edited_institutional_data_with_empty_or_remote_values(): void
    {
        $this->signedPost($this->applicationPayload())->assertOk();
        $this->signedPost($this->tenantPayload('active'))->assertOk();
        $organization = Organization::query()->sole();
        $organization->update(['name' => 'Nome editado localmente', 'phone' => '(11) 98888-7777']);
        $payload = $this->tenantPayload('active');
        $payload['customer']['name'] = 'Nome remoto posterior';
        $payload['customer']['phone'] = '';
        $this->signedPost($payload)->assertOk();
        $this->assertSame('Nome editado localmente', $organization->fresh()->name);
        $this->assertSame('(11) 98888-7777', $organization->fresh()->phone);
    }

    public function test_provisioned_suspended_tenant_remains_created_but_commercially_blocked(): void
    {
        $this->signedPost($this->applicationPayload())->assertOk();
        $this->signedPost($this->tenantPayload('suspended'))->assertOk();
        $organization = Organization::query()->sole();
        $this->assertSame('provisioned', $organization->provisioning_status);
        $this->assertSame('suspended', $organization->licensing_status);
        $this->assertFalse($organization->isCommerciallyAuthorized());
    }

    public function test_activation_email_uses_only_active_domain_and_avoids_redundant_customer_message(): void
    {
        Mail::fake();
        config()->set('app.url', 'https://atendimento.erpro.cloud');
        $organization = Organization::query()->create(['name' => 'Cliente', 'email' => 'admin@cliente.test', 'is_active' => true]);
        $admin = User::factory()->create(['organization_id' => $organization->id, 'name' => 'Admin', 'email' => 'admin@cliente.test']);
        $domain = OrganizationDomain::query()->create([
            'organization_id' => $organization->id, 'domain' => 'cliente.felitalk.test', 'type' => 'managed_subdomain',
            'status' => 'pending_verification', 'ssl_status' => 'pending', 'is_primary' => true, 'verification_token' => Str::random(48),
        ]);

        (new SendTenantActivationEmails($organization->id, $admin->id, $organization->email))->handle(app(PlatformBrevoMailService::class));
        Mail::assertSent(TenantAdminInvitationMail::class, fn ($mail) => str_starts_with($mail->accessUrl, 'https://atendimento.erpro.cloud'));
        Mail::assertNotSent(TenantActivatedMail::class);

        Mail::fake();
        $domain->update(['status' => 'active', 'ssl_status' => 'active', 'verified_at' => now()]);
        (new SendTenantActivationEmails($organization->id, $admin->id, 'customer@cliente.test'))->handle(app(PlatformBrevoMailService::class));
        Mail::assertSent(TenantAdminInvitationMail::class, fn ($mail) => $mail->accessUrl === 'https://cliente.felitalk.test');
        Mail::assertSent(TenantActivatedMail::class);
    }

    public function test_onboarding_requires_application_and_tenant_provisioning_but_preserves_legacy(): void
    {
        $organization = Organization::query()->create(['name' => 'Pending', 'plan' => 'essential', 'is_active' => true,
            'licensing_external_id' => (string) Str::uuid(), 'licensing_status' => 'licensed', 'provisioning_status' => 'pending']);
        $admin = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $this->actingAs($admin)->get(route('onboarding.show'))->assertOk()->assertSee('Aplicação aguardando registro');
        $this->signedPost($this->applicationPayload())->assertOk();
        $this->actingAs($admin)->get(route('onboarding.show'))->assertOk()->assertSee('Preparando sua organização');
        $organization->update(['provisioning_status' => 'provisioned']);
        $admin->unsetRelation('organization');
        $this->actingAs($admin)->get(route('onboarding.show'))->assertOk()->assertSee('Vamos preparar o FeliTalk');
    }

    public function test_mobile_customer_can_use_invited_account_after_web_onboarding_without_agenda(): void
    {
        Mail::fake();
        config()->set('app.url', 'https://atendimento.felitalk.test');
        URL::forceRootUrl(config('app.url'));
        URL::forceScheme('https');
        $this->signedPost($this->applicationPayload())->assertOk();
        $payload = $this->tenantPayload('active');
        $payload['entitlements'] = ['attendance' => true, 'mobile.access' => true, 'whatsapp_meta' => true, 'scheduling.enabled' => false, 'automation' => false];
        $payload['commercial_contract'] = ['schema_version' => 2, 'entitlements' => $payload['entitlements']];
        $this->signedPost($payload)->assertOk();
        $organization = Organization::query()->sole();
        $admin = User::query()->where('email', 'admin@cliente.test')->sole();
        (new SendTenantActivationEmails($organization->id, $admin->id, $organization->email))->handle(app(PlatformBrevoMailService::class));
        $setupUrl = null;
        Mail::assertSent(TenantAdminInvitationMail::class, function ($mail) use (&$setupUrl) {
            $setupUrl = $mail->setupUrl;

            return $mail->user->email === 'admin@cliente.test';
        });
        $this->assertNotNull($setupUrl);
        $password = 'SyntheticPassword-2026!';
        $this->post('/reset-password', [
            'token' => rawurldecode(basename(parse_url($setupUrl, PHP_URL_PATH))),
            'email' => $admin->email, 'password' => $password, 'password_confirmation' => $password,
        ])->assertSessionHasNoErrors();
        $admin->refresh();
        $this->assertTrue($admin->hasVerifiedEmail());

        $manager = app(OnboardingManager::class);
        $manager->start($organization, $admin);
        // Synthetic channel fixture: no connection to Meta or customer account.
        Department::query()->create(['organization_id' => $organization->id, 'name' => 'Atendimento', 'slug' => 'atendimento', 'is_active' => true]);
        WhatsappInstance::query()->create([
            'organization_id' => $organization->id, 'name' => 'Canal sintético',
            'provider' => 'whatsapp_cloud_api', 'instance_key' => 'synthetic-meta',
            'base_url' => 'https://graph.facebook.com', 'api_key' => '', 'status' => 'connected', 'is_active' => true,
            'settings' => ['cloud_api_phone_number_id' => '123', 'cloud_api_webhook_url' => 'https://example.test/webhook'],
        ]);
        $state = $manager->state($organization);
        $state->forceFill(['metadata' => array_merge($state->metadata ?? [], ['operations_saved_at' => now()->toIso8601String()])])->save();
        foreach (['organization', 'channel', 'departments', 'team', 'operations'] as $step) {
            $manager->completeStep($organization, $admin, $step);
        }
        $this->actingAs($admin)->post(route('onboarding.complete'))->assertSessionHas('success')->assertSessionHasNoErrors();
        $this->assertSame('completed', $manager->state($organization)->status);
        Auth::guard('web')->logout();
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/v1/mobile/login', [
            'email' => $admin->email, 'password' => $password, 'device_name' => 'Homologação',
        ])->assertOk()->json('token');
        $this->assertNotEmpty($token);
        $headers = ['Authorization' => 'Bearer '.$token];
        $this->getJson('/api/v1/mobile/onboarding', $headers)->assertOk()
            ->assertJsonPath('readiness.base_setup_completed', true)
            ->assertJsonPath('readiness.capabilities.mobile.status', 'ready')
            ->assertJsonPath('readiness.capabilities.scheduling.status', 'unavailable');
        $this->getJson('/api/v1/mobile/home', $headers)->assertOk();
        $this->getJson('/api/v1/mobile/scheduling/professionals', $headers)->assertForbidden();
        Queue::assertPushed(SendTenantActivationEmails::class, 1);
    }

    private function applicationPayload(): array
    {
        return ['schema_version' => 1, 'event_type' => 'application.register', 'occurred_at' => now()->toIso8601String(),
            'application' => ['uuid' => $this->appUuid, 'slug' => 'felitalk', 'deployment_type' => 'saas_multitenant'],
            'credentials' => ['client_id' => 'control-client', 'client_secret' => 'control-secret-'.str_repeat('x', 32), 'webhook_secret' => 'webhook-'.str_repeat('y', 40)]];
    }

    private function tenantPayload(string $status): array
    {
        return ['schema_version' => 1, 'event_type' => 'tenant.provision', 'occurred_at' => now()->toIso8601String(),
            'application' => ['uuid' => $this->appUuid, 'slug' => 'felitalk', 'deployment_type' => 'saas_multitenant'],
            'customer' => ['external_id' => 'customer-42', 'name' => 'Cliente Provisionado', 'legal_name' => 'Cliente Provisionado Ltda.',
                'document' => '12.345.678/0001-90', 'email' => 'contato@cliente.test', 'phone' => '(11) 99999-0000', 'timezone' => 'America/Sao_Paulo'],
            'license' => ['id' => 'license-10', 'status' => $status], 'plan' => ['slug' => 'business'],
            'administrator' => ['name' => 'Admin Cliente', 'email' => 'admin@cliente.test'],
            'access_domain' => ['type' => 'managed_subdomain', 'hostname' => 'cliente.felitalk.test'],
            'entitlements' => ['whatsapp_meta' => true], 'limits' => ['max_users' => 10]];
    }

    private function signedPost(array $payload, ?string $eventId = null, int|string|null $timestamp = null, ?string $signature = null)
    {
        $eventId ??= (string) Str::uuid();
        $timestamp ??= now()->timestamp;
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($signature === null) {
            openssl_sign($timestamp.'.'.$eventId.'.'.$body, $raw, $this->privateKey, OPENSSL_ALGO_SHA256);
            $signature = base64_encode($raw);
        }

        return $this->call('POST', rtrim((string) config('app.url'), '/').'/api/platform/v1/provision', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_ERPRO_EVENT_ID' => $eventId,
            'HTTP_X_ERPRO_TIMESTAMP' => (string) $timestamp, 'HTTP_X_ERPRO_SIGNATURE' => $signature,
        ], $body);
    }
}
