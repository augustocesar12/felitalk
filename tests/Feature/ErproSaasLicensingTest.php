<?php

namespace Tests\Feature;

use App\Jobs\RefreshErproLicense;
use App\Models\ErproLicenseEvent;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Services\Billing\ErproLicenseService;
use App\Services\Features\EntitlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ErproSaasLicensingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'event_engine.erpro_url' => 'https://erpro.example.test',
            'event_engine.erpro_app_slug' => 'felitalk',
            'event_engine.erpro_saas_client_id' => 'felitalk-service',
            'event_engine.erpro_saas_client_secret' => 'service-secret',
            'event_engine.erpro_webhook_secret' => str_repeat('w', 48),
        ]);
    }

    public function test_sync_persists_authoritative_snapshot_entitlements_limits_and_identity(): void
    {
        [$organization, $license] = $this->fixture();
        Http::fake(['https://erpro.example.test/api/licensing/validate' => Http::response($this->validPayload($organization), 200)]);

        $result = app(ErproLicenseService::class)->refresh($license, true);

        $this->assertTrue($result->snapshot['valid']);
        $this->assertSame(2, $result->snapshot['schema_version']);
        $this->assertSame(10, data_get($result->snapshot, 'commercial_contract.limits.agents.effective'));
        $this->assertSame(1, data_get($result->snapshot, 'billing.pending_count'));
        $this->assertTrue($result->snapshot['entitlements']['crm']);
        $this->assertFalse($result->snapshot['entitlements']['meetings']);
        $this->assertSame(25, $result->snapshot['limits']['crm']);
        $this->assertSame(25, app(ErproLicenseService::class)->limit($result, 'crm'));
        $this->assertNotNull($result->last_check_attempt_at);
        $this->assertNotNull($result->last_validated_at);
        $this->assertSame('licensed', $organization->fresh()->licensing_status);
        Http::assertSent(fn ($request) => $request->hasHeader('X-ERPRO-CLIENT-ID', 'felitalk-service')
            && $request['tenant_external_id'] === $organization->licensing_external_id
            && ! isset($request['installation_uuid']));
    }

    public function test_local_feature_flag_cannot_grant_an_entitlement_denied_by_erpro(): void
    {
        [$organization, $license] = $this->fixture();
        $organization->update(['settings' => ['feature_entitlements' => ['meetings' => true]]]);
        $license->update([
            'snapshot' => $this->validPayload($organization),
            'checked_at' => now(),
            'last_check_attempt_at' => now(),
            'valid_until' => now()->addHour(),
        ]);

        $this->assertFalse(app(EntitlementService::class)->allows($organization->fresh(), 'meetings'));
    }

    public function test_meta_slug_mapping_accepts_erpro_slug_without_overriding_an_explicit_canonical_denial(): void
    {
        config(['event_engine.module_map' => []]); // Alias must work without a rebuilt config cache.
        [$organization, $license] = $this->fixture();
        $license->update([
            'snapshot' => ['valid' => true, 'entitlements' => [
                'conversations' => true,
                'evolution' => true,
                'whatsapp-meta' => true,
            ], 'modules' => []],
            'checked_at' => now(),
            'last_check_attempt_at' => now(),
            'valid_until' => now()->addHour(),
        ]);

        $service = app(ErproLicenseService::class);
        $this->assertTrue($service->allows($license, 'whatsapp_meta'));
        $this->assertTrue($service->allows($license, 'evolution'));

        $license->update(['snapshot' => ['valid' => true, 'entitlements' => [
            'whatsapp_meta' => false,
            'whatsapp-meta' => true,
        ], 'modules' => ['whatsapp-meta']]]);
        $this->assertFalse($service->allows($license, 'whatsapp_meta'));

        $license->update(['snapshot' => ['valid' => true, 'entitlements' => [
            'whatsapp_meta' => true,
            'whatsapp-meta' => false,
        ], 'modules' => []]]);
        $this->assertTrue($service->allows($license, 'whatsapp_meta'));
    }

    public function test_transport_failure_preserves_last_valid_grant_but_explicit_denial_revokes_immediately(): void
    {
        [$organization, $license] = $this->fixture();
        $license->update([
            'snapshot' => $this->validPayload($organization),
            'checked_at' => now()->subHour(),
            'last_check_attempt_at' => now()->subHour(),
            'last_validated_at' => now()->subHour(),
            'valid_until' => now()->addHour(),
        ]);
        Http::fake(['*' => Http::sequence()
            ->pushFailedConnection()
            ->push([
                'valid' => false,
                'reason' => 'license_revoked',
                'deployment_type' => 'saas_multitenant',
                'status' => 'revoked',
                'tenant' => ['external_id' => $organization->licensing_external_id],
                'product' => ['slug' => 'felitalk'],
            ], 423)]);

        $afterFailure = app(ErproLicenseService::class)->refresh($license, true);
        $this->assertTrue($afterFailure->snapshot['valid']);
        $this->assertNotNull($afterFailure->last_failed_at);
        $this->assertTrue(app(ErproLicenseService::class)->allows($afterFailure, 'crm'));

        $denied = app(ErproLicenseService::class)->refresh($afterFailure, true);

        $this->assertFalse($denied->snapshot['valid'], 'Explicit denial must replace the cached valid snapshot. Error: '.($denied->last_error ?? 'none'));
        $this->assertFalse(app(ErproLicenseService::class)->allows($denied, 'crm'), 'Denied snapshot must not grant CRM.');
        $this->assertSame('revoked', $organization->fresh()->licensing_status);
    }

    public function test_signed_webhook_is_tenant_scoped_and_idempotent(): void
    {
        Queue::fake();
        [$organization, $license] = $this->fixture();
        $payload = [
            'event_id' => (string) Str::uuid(),
            'type' => 'entitlements.updated',
            'occurred_at' => now()->toIso8601String(),
            'product' => ['slug' => 'felitalk'],
            'tenant' => ['external_id' => $organization->licensing_external_id],
            'license' => ['id' => 77, 'status' => 'active'],
        ];

        $this->postSignedWebhook($payload)->assertAccepted()->assertJson(['accepted' => true]);
        Queue::assertPushed(RefreshErproLicense::class, fn ($job) => $job->licenseId === $license->id && $job->eventId !== null);
        $this->postSignedWebhook($payload)->assertOk()->assertJson(['accepted' => true, 'duplicate' => true]);
        $this->assertDatabaseCount('erpro_license_events', 1);

        $payload['event_id'] = (string) Str::uuid();
        $payload['tenant']['external_id'] = (string) Str::uuid();
        $this->postSignedWebhook($payload)->assertNotFound();
    }

    public function test_pending_webhook_event_is_reconciled_without_queue_worker(): void
    {
        [$organization, $license] = $this->fixture();
        $payload = [
            'event_id' => (string) Str::uuid(),
            'type' => 'entitlements.updated',
            'occurred_at' => now()->toIso8601String(),
            'product' => ['slug' => 'felitalk'],
            'tenant' => ['external_id' => $organization->licensing_external_id],
            'license' => ['id' => 77, 'status' => 'active'],
        ];
        $contract = $this->validPayload($organization);
        $contract['contract_revision'] = str_repeat('a', 64);
        Http::fake(['*' => Http::response($contract, 200)]);

        ErproLicenseEvent::create([
            'event_id' => $payload['event_id'],
            'event_type' => $payload['type'],
            'tenant_external_id' => $organization->licensing_external_id,
            'organization_id' => $organization->id,
            'status' => 'accepted',
            'payload' => $payload,
            'received_at' => now(),
        ]);
        $this->artisan('licensing:refresh-events')->assertSuccessful();

        $this->assertDatabaseHas('erpro_license_events', [
            'event_id' => $payload['event_id'],
            'status' => 'applied',
        ]);
        $this->assertNotNull($license->fresh()->checked_at);
        $this->assertSame(str_repeat('a', 64), data_get($license->fresh()->snapshot, 'contract_revision'));
    }

    public function test_entitlement_webhook_refresh_revokes_a_previous_local_grant(): void
    {
        Queue::fake();
        [$organization, $license] = $this->fixture();
        $initial = $this->validPayload($organization);
        $initial['entitlements']['ai'] = true;
        $initial['commercial_contract']['entitlements']['ai'] = true;
        $license->update([
            'snapshot' => $initial, 'checked_at' => now(), 'last_check_attempt_at' => now(),
            'last_validated_at' => now(), 'valid_until' => now()->addHour(),
        ]);
        $this->assertTrue($organization->fresh()->hasFeature('ai'));

        $updated = $this->validPayload($organization);
        $updated['entitlements']['ai'] = false;
        $updated['commercial_contract']['entitlements']['ai'] = false;
        $updated['license']['modules'] = ['crm'];
        Http::fake(['*' => Http::response($updated, 200)]);
        $payload = [
            'event_id' => (string) Str::uuid(), 'type' => 'entitlements.updated',
            'occurred_at' => now()->toIso8601String(), 'product' => ['slug' => 'felitalk'],
            'tenant' => ['external_id' => $organization->licensing_external_id],
            'license' => ['id' => 77, 'status' => 'active'],
        ];

        $this->postSignedWebhook($payload)->assertAccepted();
        $event = ErproLicenseEvent::query()->where('event_id', $payload['event_id'])->sole();
        (new RefreshErproLicense($license->id, null, $event->id))->handle(app(ErproLicenseService::class));

        $this->assertFalse($organization->fresh()->hasFeature('ai'));
        $this->assertSame('applied', $event->fresh()->status);
        $this->assertFalse(data_get($license->fresh()->snapshot, 'commercial_contract.entitlements.ai'));
    }

    public function test_webhook_rejects_invalid_signature_and_expired_timestamp(): void
    {
        [$organization] = $this->fixture();
        $payload = [
            'event_id' => (string) Str::uuid(),
            'type' => 'license.updated',
            'occurred_at' => now()->toIso8601String(),
            'product' => ['slug' => 'felitalk'],
            'tenant' => ['external_id' => $organization->licensing_external_id],
            'license' => ['id' => 77, 'status' => 'active'],
        ];
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;

        $this->call('POST', '/webhooks/erpro/licensing', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ERPRO_TIMESTAMP' => $timestamp,
            'HTTP_X_ERPRO_SIGNATURE' => str_repeat('0', 64),
            'HTTP_X_ERPRO_EVENT_ID' => $payload['event_id'],
        ], $body)->assertUnauthorized();

        $expiredTimestamp = (string) now()->subMinutes(10)->timestamp;
        $this->call('POST', '/webhooks/erpro/licensing', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ERPRO_TIMESTAMP' => $expiredTimestamp,
            'HTTP_X_ERPRO_SIGNATURE' => hash_hmac('sha256', $expiredTimestamp.'.'.$body, (string) config('event_engine.erpro_webhook_secret')),
            'HTTP_X_ERPRO_EVENT_ID' => $payload['event_id'],
        ], $body)->assertUnauthorized();
    }

    public function test_stale_usable_snapshot_queues_only_one_background_refresh(): void
    {
        Queue::fake();
        [$organization, $license] = $this->fixture();
        $license->update([
            'snapshot' => $this->validPayload($organization),
            'checked_at' => now()->subHour(),
            'last_check_attempt_at' => now()->subHour(),
            'valid_until' => now()->addHour(),
        ]);

        $service = app(ErproLicenseService::class);
        $this->assertTrue($service->allows($license, 'crm'));
        $this->assertTrue($service->allows($license, 'crm'));
        Queue::assertPushed(RefreshErproLicense::class, 1);
    }

    public function test_audio_transcription_accepts_erpro_slug_without_bypassing_explicit_denial(): void
    {
        [$organization, $license] = $this->fixture();
        $snapshot = $this->validPayload($organization);
        $snapshot['entitlements'] = ['audio-transcription' => true];
        $license->update(['status' => 'active', 'snapshot' => $snapshot, 'checked_at' => now(), 'last_validated_at' => now(), 'valid_until' => now()->addHour()]);
        Http::fake();
        $service = app(ErproLicenseService::class);
        $this->assertTrue($service->allows($license, 'audio_transcription'));
        $snapshot['entitlements']['audio_transcription'] = false;
        $license->update(['snapshot' => $snapshot]);
        $this->assertFalse($service->allows($license, 'audio_transcription'));
        Http::assertNothingSent();
    }

    private function fixture(): array
    {
        $organization = Organization::create([
            'name' => 'Tenant FeliTalk',
            'licensing_external_id' => (string) Str::uuid(),
            'licensing_status' => 'pending_activation',
            'settings' => [],
            'is_active' => true,
        ]);
        $license = OrganizationLicense::create([
            'organization_id' => $organization->id,
            'erpro_tenant_id' => $organization->licensing_external_id,
            'deployment_type' => 'saas_multitenant',
            'credentials' => [],
            'status' => 'pending_activation',
        ]);

        return [$organization, $license];
    }

    private function validPayload(Organization $organization): array
    {
        return [
            'valid' => true,
            'schema_version' => 2,
            'reason' => 'ok',
            'deployment_type' => 'saas_multitenant',
            'status' => 'active',
            'customer' => ['id' => 12, 'name' => 'Cliente', 'status' => 'active'],
            'tenant' => ['id' => 34, 'external_id' => $organization->licensing_external_id, 'name' => 'Tenant FeliTalk', 'status' => 'active'],
            'product' => ['id' => 56, 'slug' => 'felitalk', 'name' => 'FeliTalk', 'status' => 'active'],
            'plan' => ['id' => 78, 'slug' => 'pro', 'name' => 'Pro', 'status' => 'active'],
            'entitlements' => ['crm' => true, 'meetings' => false],
            'limits' => ['crm' => 25],
            'commercial_contract' => [
                'entitlements' => ['crm' => true, 'felimeet' => false],
                'limits' => [
                    'agents' => ['unit' => 'users', 'base' => 8, 'addon' => 2, 'effective' => 10, 'unlimited' => false],
                ],
            ],
            'billing' => ['charges' => [['id' => 42, 'status' => 'PENDING', 'amount_cents' => 12990]], 'pending_count' => 1, 'synced_at' => now()->toIso8601String()],
            'license' => ['id' => 77, 'modules' => ['crm'], 'expires_at' => now()->addMonth()->toDateString(), 'grace_until' => null],
            'expires_at' => now()->addMonth()->toDateString(),
            'validated_at' => now()->toIso8601String(),
        ];
    }

    private function postSignedWebhook(array $payload)
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;

        return $this->call('POST', '/webhooks/erpro/licensing', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ERPRO_TIMESTAMP' => $timestamp,
            'HTTP_X_ERPRO_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, (string) config('event_engine.erpro_webhook_secret')),
            'HTTP_X_ERPRO_EVENT_ID' => $payload['event_id'],
        ], $body);
    }
}
