<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PlatformRegistration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $opensslConfig = base_path('vendor/phpseclib/phpseclib/phpseclib/openssl.cnf');
        $key = openssl_pkey_new(['config' => $opensslConfig, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey, null, ['config' => $opensslConfig]);
        $this->privateKey = $privateKey;
        config()->set('event_engine.erpro_provisioning_public_key', openssl_pkey_get_details($key)['key']);
        $this->appUuid = (string) Str::uuid();
    }

    public function test_application_registration_requires_valid_signature_and_encrypts_credentials(): void
    {
        $response = $this->signedPost($this->applicationPayload())->assertOk()->assertJson(['success' => true, 'status' => 'registered']);
        $registration = PlatformRegistration::query()->sole();
        $this->assertSame('control-secret-'.str_repeat('x', 32), $registration->client_secret);
        $raw = \DB::table('platform_registrations')->value('client_secret');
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
            'customer' => ['external_id' => 'customer-42', 'name' => 'Cliente Provisionado'],
            'license' => ['id' => 'license-10', 'status' => $status], 'plan' => ['slug' => 'business'],
            'entitlements' => ['whatsapp_meta' => true], 'limits' => ['max_users' => 10]];
    }

    private function signedPost(array $payload, ?string $eventId = null, int|string|null $timestamp = null, ?string $signature = null)
    {
        $eventId ??= (string) Str::uuid();
        $timestamp ??= now()->timestamp;
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($signature === null) { openssl_sign($timestamp.'.'.$eventId.'.'.$body, $raw, $this->privateKey, OPENSSL_ALGO_SHA256); $signature = base64_encode($raw); }
        return $this->call('POST', '/api/platform/v1/provision', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_ERPRO_EVENT_ID' => $eventId,
            'HTTP_X_ERPRO_TIMESTAMP' => (string) $timestamp, 'HTTP_X_ERPRO_SIGNATURE' => $signature,
        ], $body);
    }
}
