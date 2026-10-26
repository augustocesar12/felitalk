<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\EvolutionGoProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WhatsappOnboardingReliabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.evolution_go.base_url', 'http://evolution.test');
        config()->set('services.evolution_go.global_api_key', 'global-secret');
        config()->set('services.evolution_go.default_country_code', '55');
    }

    #[DataProvider('channelNames')]
    public function test_new_channel_accepts_optional_name_without_renaming_on_reconnect(?string $name, string $expected, string $mode): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'http://evolution.test/instance/create' => Http::response(['data' => ['id' => 'named-remote', 'token' => 'token-1']]),
            'http://evolution.test/instance/connect' => Http::response(['data' => ['Qrcode' => 'qr', 'PairingCode' => '1234']]),
            'http://evolution.test/instance/pair' => Http::response(['data' => ['PairingCode' => '1234']]),
            'http://evolution.test/instance/status' => Http::response(['data' => ['Connected' => true, 'LoggedIn' => true]]),
        ]);
        $admin = $this->admin();
        $this->actingAs($admin)->postJson(route('onboarding.whatsapp.connect'), [
            'mode' => $mode, 'phone' => '11999999999', 'name' => $name,
        ])->assertOk();
        $instance = WhatsappInstance::query()->sole();
        $this->assertSame($expected, $instance->name);
        $this->assertStringStartsWith('org-'.$admin->organization_id.'-', $instance->instance_key);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/instance/create')
            && ! str_contains(json_encode($request->data()), $expected));
        $instance->update(['phone_number' => '5511999999999']);

        foreach ([null, $instance->id] as $selectedId) {
            $this->postJson(route('onboarding.whatsapp.connect'), [
                'mode' => 'qr', 'instance_id' => $selectedId, 'name' => 'Não substituir',
            ])->assertOk()->assertJsonPath('code', 'already_connected');
            $this->assertSame($expected, $instance->fresh()->name);
            $this->assertDatabaseCount('whatsapp_instances', 1);
        }
    }

    public static function channelNames(): array
    {
        return [
            'legacy' => [null, 'WhatsApp principal', 'qr'],
            'blank' => ['   ', 'WhatsApp principal', 'qr'],
            'custom qr' => ['  Comercial São Paulo  ', 'Comercial São Paulo', 'qr'],
            'custom pairing' => ['Suporte', 'Suporte', 'pairing_code'],
            'maximum length' => [str_repeat('á', 255), str_repeat('á', 255), 'qr'],
        ];
    }

    public function test_invalid_channel_names_are_rejected_without_provider_io(): void
    {
        Http::fake();
        $this->actingAs($this->admin());
        foreach ([str_repeat('á', 256), ['invalid']] as $name) {
            $this->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr', 'name' => $name])
                ->assertUnprocessable()->assertJsonValidationErrors('name');
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('whatsapp_instances', 0);
    }

    public function test_qr_is_normalized_directly_from_connect_response_without_extra_request(): void
    {
        Http::fake([
            'http://evolution.test/instance/create' => Http::response(['data' => ['id' => 'remote-1', 'token' => 'token-1']]),
            'http://evolution.test/instance/connect' => Http::response(['data' => ['Qrcode' => 'base64-qr', 'status' => 'connecting']]),
        ]);
        $this->actingAs($this->admin())->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr'])
            ->assertOk()->assertJsonPath('qr_code', 'data:image/png;base64,base64-qr')->assertJsonStructure(['expires_at', 'correlation_id']);
        Http::assertSentCount(2);
    }

    public function test_async_qr_initialization_retries_known_pending_response_then_succeeds(): void
    {
        Http::fake([
            'http://evolution.test/instance/create' => Http::response(['data' => ['id' => 'remote-1', 'token' => 'token-1']]),
            'http://evolution.test/instance/connect' => Http::response(['message' => 'success']),
            'http://evolution.test/instance/qr' => Http::sequence()
                ->push(['error' => 'no QR code available. Please wait a moment and try again'], 400)
                ->push(['data' => ['Qrcode' => 'ready-qr']], 200),
        ]);

        $this->actingAs($this->admin())->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr'])
            ->assertOk()->assertJsonPath('qr_code', 'data:image/png;base64,ready-qr');
        Http::assertSentCount(4);
    }

    public function test_transport_connected_without_login_remains_awaiting_pairing(): void
    {
        Http::fake(['http://evolution.test/instance/status' => Http::response([
            'data' => ['Connected' => true, 'LoggedIn' => false],
        ])]);
        $instance = new WhatsappInstance(['remote_instance_id' => 'remote-1', 'api_key' => 'token-1']);

        $status = app(EvolutionGoProvisioningService::class)->getConnectionStatus($instance);

        $this->assertFalse($status->connected);
        $this->assertTrue($status->ready);
        $this->assertSame('awaiting_pairing', $status->status);
    }

    public function test_login_without_transport_is_not_reported_as_connected(): void
    {
        Http::fake(['http://evolution.test/instance/status' => Http::response([
            'data' => ['Connected' => false, 'LoggedIn' => true],
        ])]);
        $instance = new WhatsappInstance(['remote_instance_id' => 'remote-1', 'api_key' => 'token-1']);

        $status = app(EvolutionGoProvisioningService::class)->getConnectionStatus($instance);

        $this->assertFalse($status->connected);
    }

    public function test_async_pairing_initialization_retries_provider_500_then_succeeds(): void
    {
        Http::fake([
            'http://evolution.test/instance/create' => Http::response(['data' => ['id' => 'remote-1', 'token' => 'token-1']]),
            'http://evolution.test/instance/connect' => Http::response(['message' => 'success']),
            'http://evolution.test/instance/pair' => Http::sequence()
                ->push(['error' => 'failed to initialize client for pairing'], 500)
                ->push(['data' => ['PairingCode' => '8765-4321']], 200),
        ]);

        $this->actingAs($this->admin())->postJson(route('onboarding.whatsapp.connect'), [
            'mode' => 'pairing_code', 'phone' => '17996655079',
        ])->assertOk()->assertJsonPath('pairing_code', '8765-4321');
        Http::assertSentCount(5);
    }

    public function test_permanent_qr_400_is_not_retried(): void
    {
        Http::fake([
            'http://evolution.test/instance/create' => Http::response(['data' => ['id' => 'remote-1', 'token' => 'token-1']]),
            'http://evolution.test/instance/connect' => Http::response(['message' => 'success']),
            'http://evolution.test/instance/qr' => Http::response(['error' => 'invalid QR code format'], 400),
        ]);

        $this->actingAs($this->admin())->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr'])
            ->assertStatus(502)->assertJsonPath('code', 'provider_error')->assertJsonPath('retryable', false);
        Http::assertSentCount(4); // Includes the final authentication check.
    }

    public function test_exhausted_client_initialization_stops_requesting_user_retries(): void
    {
        Http::fake([
            'http://evolution.test/instance/create' => Http::response(['data' => ['id' => 'remote-1', 'token' => 'token-1']]),
            'http://evolution.test/instance/connect' => Http::response(['message' => 'success']),
            'http://evolution.test/instance/qr' => Http::response(['error' => 'no QR code available. Please wait a moment and try again'], 400),
        ]);

        $this->actingAs($this->admin())->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr'])
            ->assertStatus(502)->assertJsonPath('code', 'provider_initialization_failed')
            ->assertJsonPath('retryable', false);
        Http::assertSentCount(5); // Includes the final authentication check.
    }

    public function test_stale_local_connected_state_is_reconciled_with_logged_in_state(): void
    {
        $admin = $this->admin();
        WhatsappInstance::query()->create([
            'organization_id' => $admin->organization_id, 'name' => 'Principal', 'provider' => 'evolution_go',
            'instance_key' => 'test', 'remote_instance_id' => 'remote-1', 'base_url' => 'http://evolution.test',
            'api_key' => 'token-1', 'status' => 'connected', 'is_active' => true,
        ]);
        Http::fake([
            'http://evolution.test/instance/status' => Http::response(['data' => ['Connected' => true, 'LoggedIn' => false]]),
            'http://evolution.test/instance/connect' => Http::response(['data' => ['Qrcode' => 'fresh-qr']]),
        ]);

        $this->actingAs($admin)->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr'])
            ->assertOk()->assertJsonPath('qr_code', 'data:image/png;base64,fresh-qr');
        $this->assertSame('awaiting_pairing', WhatsappInstance::query()->sole()->status);
    }

    public function test_authenticated_provider_recovers_local_error_without_requesting_another_qr(): void
    {
        $admin = $this->admin();
        WhatsappInstance::query()->create([
            'organization_id' => $admin->organization_id, 'name' => 'Principal', 'provider' => 'evolution_go',
            'instance_key' => 'test', 'remote_instance_id' => 'remote-1', 'base_url' => 'http://evolution.test',
            'api_key' => 'token-1', 'status' => 'error', 'provisioning_error' => 'provider_error:request_qr_code:400', 'is_active' => true,
        ]);
        Http::fake([
            'http://evolution.test/instance/status' => Http::response(['data' => ['Connected' => true, 'LoggedIn' => true]]),
            'http://evolution.test/instance/info/*' => Http::response(['data' => ['jid' => '5517996655079@s.whatsapp.net']]),
        ]);

        $this->actingAs($admin)->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr'])
            ->assertOk()->assertJsonPath('code', 'already_connected')->assertJsonPath('connected', true);
        $instance = WhatsappInstance::query()->sole();
        $this->assertSame('connected', $instance->status);
        $this->assertNull($instance->provisioning_error);
        $this->assertSame('5517996655079', $instance->phone_number);
        Http::assertSentCount(2);
    }

    public function test_qr_failure_after_successful_authentication_keeps_instance_connected(): void
    {
        $admin = $this->admin();
        WhatsappInstance::query()->create([
            'organization_id' => $admin->organization_id, 'name' => 'Principal', 'provider' => 'evolution_go',
            'instance_key' => 'test', 'remote_instance_id' => 'remote-1', 'base_url' => 'http://evolution.test',
            'api_key' => 'token-1', 'status' => 'disconnected', 'is_active' => true,
        ]);
        Http::fake([
            'http://evolution.test/instance/status' => Http::sequence()
                ->push(['data' => ['Connected' => false, 'LoggedIn' => false]])
                ->push(['data' => ['Connected' => true, 'LoggedIn' => true]]),
            'http://evolution.test/instance/connect' => Http::response(['message' => 'success']),
            'http://evolution.test/instance/qr' => Http::response(['error' => 'already connected'], 400),
            'http://evolution.test/instance/info/*' => Http::response(['data' => ['jid' => '5517996655079@s.whatsapp.net']]),
        ]);

        $this->actingAs($admin)->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr'])
            ->assertOk()->assertJsonPath('connected', true);
        $this->assertSame('connected', WhatsappInstance::query()->sole()->status);
    }

    public function test_provider_connect_conflict_resumes_existing_challenge(): void
    {
        $admin = $this->admin();
        WhatsappInstance::query()->create([
            'organization_id' => $admin->organization_id, 'name' => 'Principal', 'provider' => 'evolution_go',
            'instance_key' => 'test', 'remote_instance_id' => 'remote-1', 'base_url' => 'http://evolution.test',
            'api_key' => 'token-1', 'status' => 'disconnected', 'is_active' => true,
        ]);
        Http::fake([
            'http://evolution.test/instance/connect' => Http::response(['error' => 'connection already in progress'], 409),
            'http://evolution.test/instance/status' => Http::response(['data' => ['Connected' => true, 'LoggedIn' => false]]),
            'http://evolution.test/instance/qr' => Http::response(['data' => ['Qrcode' => 'resumed-qr']]),
        ]);

        $this->actingAs($admin)->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr'])
            ->assertOk()->assertJsonPath('qr_code', 'data:image/png;base64,resumed-qr');
        Http::assertSentCount(4); // Includes the initial authentication check.
    }

    public function test_empty_qr_and_empty_pairing_are_structured_failures(): void
    {
        Http::fake([
            'http://evolution.test/instance/create' => Http::response(['data' => ['id' => 'remote-1', 'token' => 'token-1']]),
            'http://evolution.test/instance/connect' => Http::response(['message' => 'ok']),
            'http://evolution.test/instance/qr' => Http::response(['data' => []]),
        ]);
        $admin = $this->admin();
        $this->actingAs($admin)->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr'])
            ->assertStatus(502)->assertJsonPath('code', 'invalid_response');

        Http::fake([
            'http://evolution.test/instance/connect' => Http::response(['message' => 'ok']),
            'http://evolution.test/instance/pair' => Http::response(['data' => []]),
        ]);
        $this->actingAs($admin)->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'pairing_code', 'phone' => '11999999999'])
            ->assertStatus(502)->assertJsonPath('code', 'invalid_response');
    }

    public function test_phone_normalization_accepts_local_plus_country_and_country_digits(): void
    {
        $admin = $this->admin();
        foreach ([['17996655079', '5517996655079'], ['+5517996655079', '5517996655079'], ['5517996655079', '5517996655079']] as [$input, $expected]) {
            WhatsappInstance::query()->delete();
            Http::fake([
                'http://evolution.test/instance/create' => Http::response(['data' => ['id' => 'remote-'.md5($input), 'token' => 'token-1']]),
                'http://evolution.test/instance/connect' => Http::response(['message' => 'ok']),
                'http://evolution.test/instance/pair' => Http::response(['data' => ['PairingCode' => '1234']]),
            ]);
            $this->actingAs($admin)->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'pairing_code', 'phone' => $input])->assertOk();
            Http::assertSent(fn ($request) => ! str_ends_with($request->url(), '/instance/pair') || $request['phone'] === $expected);
        }
    }

    public function test_invalid_phone_is_rejected_before_provider_io(): void
    {
        Http::fake();
        $this->actingAs($this->admin())->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'pairing_code', 'phone' => '123'])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_phone');
        Http::assertNothingSent();
    }

    #[DataProvider('permanentAndTransientProviderErrors')]
    public function test_provider_http_errors_are_classified(int $status, string $category, bool $retryable): void
    {
        Http::fake(['http://evolution.test/instance/create' => Http::response(['code' => 'provider-code'], $status)]);
        $this->actingAs($this->admin())->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr'])
            ->assertStatus($status === 409 ? 409 : ($status === 429 ? 429 : 502))
            ->assertJsonPath('code', $category)->assertJsonPath('retryable', $retryable);
    }

    public static function permanentAndTransientProviderErrors(): array
    {
        return [[401, 'authentication', false], [403, 'authentication', false], [404, 'not_found', false], [409, 'conflict', false], [429, 'rate_limit', true], [500, 'unavailable', true]];
    }

    public function test_timeout_is_a_safe_structured_error(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));
        $admin = $this->admin();
        $this->actingAs($admin)->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr'])
            ->assertStatus(502)->assertJsonPath('code', 'timeout')->assertJsonPath('retryable', true);
    }

    public function test_invalid_json_is_a_safe_structured_error(): void
    {
        $admin = $this->admin();
        Http::fake(['http://evolution.test/instance/create' => Http::response('not-json', 200)]);
        $this->actingAs($admin)->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr'])
            ->assertStatus(502)->assertJsonPath('code', 'invalid_response');
    }

    public function test_failed_creation_reuses_local_instance_and_connected_state_is_protected(): void
    {
        $admin = $this->admin();
        Http::fake([
            'http://evolution.test/instance/create' => Http::sequence()
                ->push([], 500)->push(['data' => ['id' => 'remote-1', 'token' => 'token-1']], 200),
            'http://evolution.test/instance/connect' => Http::response(['data' => ['Qrcode' => 'qr']]),
            'http://evolution.test/instance/status' => Http::response(['data' => ['Connected' => true, 'LoggedIn' => true]]),
            'http://evolution.test/instance/info/*' => Http::response(['data' => ['jid' => '5517996655079@s.whatsapp.net']]),
        ]);
        $this->actingAs($admin)->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr'])->assertStatus(502);
        $this->assertDatabaseCount('whatsapp_instances', 1);
        $this->actingAs($admin)->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr'])->assertOk();
        $this->assertDatabaseCount('whatsapp_instances', 1);
        WhatsappInstance::query()->first()->update(['status' => 'connected']);
        $this->actingAs($admin)->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr'])
            ->assertOk()->assertJsonPath('code', 'already_connected')->assertJsonPath('connected', true);
    }

    public function test_missing_instance_and_expired_challenge_have_explicit_states(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->getJson(route('onboarding.whatsapp.status'))->assertJsonPath('status', 'not_created');
        WhatsappInstance::query()->create([
            'organization_id' => $admin->organization_id, 'name' => 'Principal', 'provider' => 'evolution_go',
            'instance_key' => 'test', 'remote_instance_id' => 'remote', 'base_url' => 'http://evolution.test',
            'api_key' => 'token', 'status' => 'awaiting_pairing', 'pairing_expires_at' => now()->subSecond(), 'is_active' => true,
        ]);
        $this->actingAs($admin)->getJson(route('onboarding.whatsapp.status'))->assertJsonPath('status', 'expired');
    }

    public function test_reconnection_and_status_use_the_selected_older_instance(): void
    {
        $admin = $this->admin();
        $older = WhatsappInstance::query()->create([
            'organization_id' => $admin->organization_id, 'name' => 'Older', 'provider' => 'evolution_go',
            'instance_key' => 'older', 'remote_instance_id' => 'remote-older', 'base_url' => 'http://evolution.test',
            'api_key' => 'older-token', 'status' => 'disconnected', 'is_active' => true,
        ]);
        $newer = WhatsappInstance::query()->create([
            'organization_id' => $admin->organization_id, 'name' => 'Newer', 'provider' => 'evolution_go',
            'instance_key' => 'newer', 'remote_instance_id' => 'remote-newer', 'base_url' => 'http://evolution.test',
            'api_key' => 'newer-token', 'status' => 'awaiting_pairing', 'is_active' => true,
        ]);
        Http::fake(function ($request) {
            $this->assertSame('remote-older', $request->header('instanceId')[0] ?? null);
            if (str_ends_with($request->url(), '/instance/status')) {
                return Http::response(['data' => ['Connected' => false, 'LoggedIn' => false]]);
            }

            return Http::response(['data' => ['Qrcode' => 'older-qr']]);
        });

        $this->actingAs($admin)->postJson(route('onboarding.whatsapp.connect'), [
            'mode' => 'qr', 'instance_id' => $older->id,
        ])->assertOk()->assertJsonPath('qr_code', 'data:image/png;base64,older-qr');
        $this->actingAs($admin)->getJson(route('onboarding.whatsapp.status', ['instance_id' => $older->id]))
            ->assertOk()->assertJsonPath('qr_code', 'data:image/png;base64,older-qr');
        $this->assertSame('awaiting_pairing', $older->fresh()->status);
        $this->assertSame('awaiting_pairing', $newer->fresh()->status);
    }

    public function test_reconnection_rejects_an_instance_from_another_organization(): void
    {
        $admin = $this->admin();
        $otherAdmin = $this->admin();
        $foreign = WhatsappInstance::query()->create([
            'organization_id' => $otherAdmin->organization_id, 'name' => 'Foreign', 'provider' => 'evolution_go',
            'instance_key' => 'foreign', 'remote_instance_id' => 'remote-foreign',
            'base_url' => 'http://evolution.test', 'api_key' => 'foreign-token',
            'status' => 'disconnected', 'is_active' => true,
        ]);
        Http::fake();

        $this->actingAs($admin)->postJson(route('onboarding.whatsapp.connect'), [
            'mode' => 'qr', 'instance_id' => $foreign->id,
        ])->assertNotFound();
        $this->actingAs($admin)->getJson(route('onboarding.whatsapp.status', ['instance_id' => $foreign->id]))
            ->assertNotFound();
        Http::assertNothingSent();
    }

    private function admin(): User
    {
        $organization = Organization::query()->create(['name' => 'Tenant', 'plan' => Organization::PLAN_ESSENTIAL, 'is_active' => true]);
        $user = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true, 'email_verified_at' => now()]);

        return $user;
    }
}
