<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\EvolutionGoConnectionStateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class WhatsappConnectionIntentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.evolution_go.base_url', 'http://evolution.test');
        config()->set('services.evolution_go.global_api_key', 'test-key');
        Http::preventStrayRequests();
    }

    public function test_add_does_not_resume_another_authenticated_channel_and_retry_reuses_attempt(): void
    {
        $user = $this->admin();
        $old = $this->channel($user, '5511999991609');
        $this->fakeChallenge();
        $payload = ['intent' => 'add', 'attempt_id' => (string) Str::uuid(), 'mode' => 'qr', 'name' => 'Suporte'];
        $response = $this->actingAs($user)->postJson(route('onboarding.whatsapp.connect'), $payload)
            ->assertOk()->assertJsonPath('status', 'awaiting_pairing')->assertJsonPath('qr_code', 'data:image/png;base64,new-qr');
        $newId = $response->json('instance_id');
        $this->assertNotSame($old->id, $newId);
        $this->assertSame('Suporte', WhatsappInstance::findOrFail($newId)->name);
        $this->postJson(route('onboarding.whatsapp.connect'), $payload)->assertOk()->assertJsonPath('instance_id', $newId);
        $payload['attempt_id'] = strtoupper($payload['attempt_id']);
        $this->postJson(route('onboarding.whatsapp.connect'), $payload)->assertOk()->assertJsonPath('instance_id', $newId);
        $this->assertDatabaseCount('whatsapp_instances', 2);
        $this->assertSame('connected', $old->fresh()->status);
        $this->assertSame('5511999991609', $old->fresh()->phone_number);
        $creates = Http::recorded(fn ($request) => str_ends_with($request->url(), '/instance/create'));
        $this->assertCount(1, $creates);
        Http::assertNotSent(fn ($request) => ($request->header('instanceId')[0] ?? '') === 'remote-'.$old->id);
    }

    public function test_completed_add_attempt_does_not_create_another_channel_when_replayed(): void
    {
        $user = $this->admin();
        $instance = $this->channel($user);
        $attempt = (string) Str::uuid();
        $instance->update(['settings' => ['driver' => 'evolution_go_native', 'onboarding_attempt_id' => $attempt]]);
        $this->fakeConnected();
        $this->actingAs($user)->postJson(route('onboarding.whatsapp.connect'), [
            'intent' => 'add', 'attempt_id' => $attempt, 'mode' => 'qr', 'name' => 'Do not rename',
        ])->assertOk()->assertJsonPath('code', 'already_connected')->assertJsonPath('instance_id', $instance->id);
        $this->assertDatabaseCount('whatsapp_instances', 1);
        $this->assertSame('Existing', $instance->fresh()->name);
        Http::assertSentCount(2);
    }

    public function test_retry_after_challenge_failure_keeps_remote_binding_and_does_not_provision_twice(): void
    {
        $user = $this->admin();
        Http::fake([
            'http://evolution.test/instance/create' => Http::response(['data' => ['id' => 'remote-new', 'token' => 'fake-token']]),
            'http://evolution.test/instance/connect' => Http::sequence()->push(['error' => 'rejected'], 400)->push(['data' => ['Qrcode' => 'new-qr']]),
            'http://evolution.test/instance/status' => Http::response(['data' => ['Connected' => false, 'LoggedIn' => false]]),
        ]);
        $payload = ['intent' => 'add', 'attempt_id' => (string) Str::uuid(), 'mode' => 'qr'];
        $failed = $this->actingAs($user)->postJson(route('onboarding.whatsapp.connect'), $payload)->assertStatus(502);
        $id = $failed->json('instance_id');
        $this->assertNotNull($id);
        $this->postJson(route('onboarding.whatsapp.connect'), $payload)->assertOk()->assertJsonPath('instance_id', $id);
        $this->assertSame('remote-new', WhatsappInstance::findOrFail($id)->remote_instance_id);
        $this->assertDatabaseCount('whatsapp_instances', 1);
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/instance/create')));
    }

    public function test_add_with_pairing_code_does_not_reuse_the_existing_channel(): void
    {
        $user = $this->admin();
        $old = $this->channel($user);
        Http::fake([
            'http://evolution.test/instance/create' => Http::response(['data' => ['id' => 'remote-new', 'token' => 'fake-token']]),
            'http://evolution.test/instance/connect' => Http::response(['message' => 'ok']),
            'http://evolution.test/instance/pair' => Http::response(['data' => ['PairingCode' => '1234-5678']]),
        ]);
        $response = $this->actingAs($user)->postJson(route('onboarding.whatsapp.connect'), [
            'intent' => 'add', 'attempt_id' => (string) Str::uuid(), 'mode' => 'pairing_code',
            'phone' => '11999998598', 'name' => 'Pairing',
        ])->assertOk()->assertJsonPath('pairing_code', '1234-5678');
        $this->assertNotSame($old->id, $response->json('instance_id'));
        $this->assertDatabaseCount('whatsapp_instances', 2);
    }

    public function test_inactive_attempt_is_not_reactivated_or_replaced(): void
    {
        $user = $this->admin();
        $instance = $this->channel($user);
        $attempt = (string) Str::uuid();
        $instance->update(['is_active' => false, 'settings' => ['onboarding_attempt_id' => $attempt]]);
        $this->actingAs($user)->postJson(route('onboarding.whatsapp.connect'), [
            'intent' => 'add', 'attempt_id' => $attempt, 'mode' => 'qr',
        ])->assertConflict();
        $this->assertDatabaseCount('whatsapp_instances', 1);
        $this->assertFalse($instance->fresh()->is_active);
        Http::assertNothingSent();
    }

    public function test_non_manager_cannot_start_an_add_attempt(): void
    {
        $user = $this->admin();
        $user->update(['role' => User::ROLE_ATTENDANT]);
        $this->actingAs($user)->postJson(route('onboarding.whatsapp.connect'), [
            'intent' => 'add', 'attempt_id' => (string) Str::uuid(), 'mode' => 'qr',
        ])->assertForbidden();
        Http::assertNothingSent();
        $this->assertDatabaseCount('whatsapp_instances', 0);
    }

    public function test_uncertain_remote_creation_is_not_repeated_with_the_same_attempt(): void
    {
        $user = $this->admin();
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('lost acknowledgement');
        });
        $payload = ['intent' => 'add', 'attempt_id' => (string) Str::uuid(), 'mode' => 'qr'];
        $first = $this->actingAs($user)->postJson(route('onboarding.whatsapp.connect'), $payload)
            ->assertConflict()->assertJsonPath('code', 'provisioning_uncertain')->assertJsonPath('retryable', false);
        $this->postJson(route('onboarding.whatsapp.connect'), $payload)->assertConflict()
            ->assertJsonPath('instance_id', $first->json('instance_id'))->assertJsonPath('code', 'provisioning_uncertain');
        $this->assertSame(1, $calls);
        $this->assertDatabaseCount('whatsapp_instances', 1);
        $this->assertTrue(WhatsappInstance::query()->sole()->settings['onboarding_remote_creation_uncertain']);
    }

    public function test_definitively_rejected_creation_can_retry_the_same_local_attempt(): void
    {
        $user = $this->admin();
        Http::fake([
            'http://evolution.test/instance/create' => Http::sequence()->push([], 401)
                ->push(['data' => ['id' => 'remote-new', 'token' => 'fake-token']]),
            'http://evolution.test/instance/connect' => Http::response(['data' => ['Qrcode' => 'new-qr']]),
        ]);
        $payload = ['intent' => 'add', 'attempt_id' => (string) Str::uuid(), 'mode' => 'qr'];
        $failed = $this->actingAs($user)->postJson(route('onboarding.whatsapp.connect'), $payload)
            ->assertStatus(502)->assertJsonPath('code', 'authentication');
        $this->postJson(route('onboarding.whatsapp.connect'), $payload)->assertOk()->assertJsonPath('instance_id', $failed->json('instance_id'));
        $this->assertDatabaseCount('whatsapp_instances', 1);
        $this->assertFalse(WhatsappInstance::query()->sole()->settings['onboarding_remote_creation_uncertain']);
    }

    public function test_lifecycle_uses_verified_phone_instead_of_payload_claim(): void
    {
        config()->set('services.evolution_go.webhook_secret', 'test-webhook-secret');
        $instance = $this->channel($this->admin(), '5511999991609');
        $this->fakeConnected();
        $this->postJson('/webhooks/evolution-go', [
            'event' => 'Connected', 'instanceId' => $instance->remote_instance_id, 'phone' => '5511000000000',
        ], ['X-Webhook-Secret' => 'test-webhook-secret'])->assertOk()->assertJsonPath('status', 'connected')
            ->assertJsonMissing(['verification_pending' => true]);
        Http::assertSentCount(2);
        $instance->refresh();
        $this->assertSame('5511999991609', $instance->phone_number);
        $this->assertSame('5511999998598', $instance->displayPhoneNumber());
        $this->assertSame('channel_identity_mismatch', $instance->provisioning_error);
    }

    public function test_explicit_reconnect_and_poll_never_select_the_latest_other_channel(): void
    {
        $user = $this->admin();
        $selected = $this->channel($user);
        $newer = $this->channel($user);
        $this->fakeConnected();
        $this->actingAs($user)->postJson(route('onboarding.whatsapp.connect'), [
            'intent' => 'reconnect', 'instance_id' => $selected->id, 'mode' => 'qr',
        ])->assertOk()->assertJsonPath('instance_id', $selected->id);
        $this->getJson(route('onboarding.whatsapp.status', ['instance_id' => $selected->id]))
            ->assertOk()->assertJsonPath('instance_id', $selected->id);
        Http::assertNotSent(fn ($request) => ($request->header('instanceId')[0] ?? '') === $newer->remote_instance_id
            || str_ends_with($request->url(), '/instance/info/'.$newer->remote_instance_id));
        $this->assertDatabaseCount('whatsapp_instances', 2);
    }

    public function test_add_attempt_is_tenant_scoped_and_foreign_reconnect_is_rejected(): void
    {
        $first = $this->admin();
        $second = $this->admin();
        $foreign = $this->channel($second);
        $this->actingAs($first)->postJson(route('onboarding.whatsapp.connect'), [
            'intent' => 'reconnect', 'instance_id' => $foreign->id, 'mode' => 'qr',
        ])->assertNotFound();
        $this->getJson(route('onboarding.whatsapp.status', ['instance_id' => $foreign->id]))->assertNotFound();
        Http::assertNothingSent();
        $this->fakeChallenge();
        $payload = ['intent' => 'add', 'attempt_id' => (string) Str::uuid(), 'mode' => 'qr'];
        $a = $this->postJson(route('onboarding.whatsapp.connect'), $payload)->assertOk()->json('instance_id');
        $b = $this->actingAs($second)->postJson(route('onboarding.whatsapp.connect'), $payload)->assertOk()->json('instance_id');
        $this->assertNotSame($a, $b);
        $this->assertSame($first->organization_id, WhatsappInstance::findOrFail($a)->organization_id);
        $this->assertSame($second->organization_id, WhatsappInstance::findOrFail($b)->organization_id);
    }

    public function test_invalid_or_ambiguous_intents_do_not_call_provider(): void
    {
        $this->actingAs($this->admin());
        foreach ([['intent' => 'add'], ['intent' => 'add', 'attempt_id' => 'invalid'],
            ['intent' => 'add', 'attempt_id' => (string) Str::uuid(), 'instance_id' => 99],
            ['intent' => 'reconnect'], ['intent' => 'unknown']] as $payload) {
            $this->postJson(route('onboarding.whatsapp.connect'), $payload + ['mode' => 'qr'])->assertUnprocessable();
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('whatsapp_instances', 0);
    }

    public function test_held_connection_lock_returns_conflict_without_creating_a_channel(): void
    {
        $user = $this->admin();
        $lock = Cache::lock('whatsapp-onboarding:'.$user->organization_id, 40);
        $this->assertTrue($lock->get());
        try {
            $this->actingAs($user)->postJson(route('onboarding.whatsapp.connect'), [
                'intent' => 'add', 'attempt_id' => (string) Str::uuid(), 'mode' => 'qr',
            ])->assertConflict()->assertJsonPath('code', 'connection_in_progress');
        } finally {
            $lock->release();
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('whatsapp_instances', 0);
    }

    public function test_filled_phone_is_preserved_even_without_history_to_avoid_racing_an_inbound(): void
    {
        $instance = $this->channel($this->admin(), '5511999991609');
        $this->fakeConnected();
        app(EvolutionGoConnectionStateService::class)->markConnected($instance);
        $this->assertSame('5511999991609', $instance->fresh()->phone_number);
        $this->assertSame('5511999998598', $instance->displayPhoneNumber());
        $this->assertTrue($instance->settings['evolution_phone_identity_mismatch']);
    }

    public function test_blank_phone_is_populated_without_an_identity_conflict(): void
    {
        $instance = $this->channel($this->admin());
        $this->fakeConnected();
        app(EvolutionGoConnectionStateService::class)->markConnected($instance);
        $this->assertSame('5511999998598', $instance->fresh()->phone_number);
        $this->assertFalse($instance->settings['evolution_phone_identity_mismatch']);
    }

    public function test_different_phone_with_history_is_visible_but_never_rewrites_channel_identity(): void
    {
        $user = $this->admin();
        $instance = $this->channel($user, '5511999991609');
        $contact = Contact::create(['organization_id' => $user->organization_id, 'name' => 'Contact', 'phone' => '5511888887777']);
        $department = Department::create(['organization_id' => $user->organization_id, 'name' => 'Support', 'slug' => 'support']);
        $conversation = Conversation::create([
            'organization_id' => $user->organization_id, 'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'whatsapp_instance_id' => $instance->id, 'status' => 'waiting',
            'metadata' => ['channel_phone_number' => '5511999991609', 'custom' => 'preserve'],
        ]);
        $metadata = $conversation->metadata;
        $this->fakeConnected();
        $this->actingAs($user)->getJson(route('onboarding.whatsapp.status', ['instance_id' => $instance->id]))
            ->assertOk()->assertJsonPath('connected', true);
        $instance->refresh();
        $this->assertSame('5511999991609', $instance->phone_number);
        $this->assertSame('5511999998598', $instance->displayPhoneNumber());
        $this->assertTrue($instance->settings['evolution_phone_identity_mismatch']);
        $this->assertSame('channel_identity_mismatch', $instance->provisioning_error);
        $this->assertSame($metadata, $conversation->fresh()->metadata);
        $this->assertSame('5511999991609', $conversation->fresh()->channelPhoneNumber());
        $this->get(route('settings.whatsapp-instances.index'))->assertOk()
            ->assertSee('5511999998598')->assertSee('5511999991609')->assertSee('Histórico preservado');
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_failed_or_empty_phone_probe_preserves_saved_number_and_connection(): void
    {
        foreach ([Http::response([], 503), Http::response(['data' => ['jid' => 'untrusted@g.us']])] as $response) {
            $instance = $this->channel($this->admin(), '5511999991609');
            Http::fake(['http://evolution.test/instance/info/*' => $response]);
            app(EvolutionGoConnectionStateService::class)->markConnected($instance);
            $this->assertSame('connected', $instance->fresh()->status);
            $this->assertSame('5511999991609', $instance->phone_number);
            $this->assertArrayNotHasKey('evolution_connected_phone_number', $instance->settings);
        }
    }

    private function fakeChallenge(): void
    {
        Http::fake([
            'http://evolution.test/instance/create' => fn () => Http::response(['data' => ['id' => (string) Str::uuid(), 'token' => 'fake-token']]),
            'http://evolution.test/instance/connect' => Http::response(['data' => ['Qrcode' => 'new-qr']]),
            'http://evolution.test/instance/status' => Http::response(['data' => ['Connected' => false, 'LoggedIn' => false]]),
        ]);
    }

    private function fakeConnected(): void
    {
        Http::fake([
            'http://evolution.test/instance/status' => Http::response(['data' => ['Connected' => true, 'LoggedIn' => true]]),
            'http://evolution.test/instance/info/*' => Http::response(['data' => ['jid' => '5511999998598@s.whatsapp.net']]),
        ]);
    }

    private function admin(): User
    {
        $organization = Organization::create(['name' => 'Tenant', 'plan' => Organization::PLAN_ESSENTIAL, 'is_active' => true]);

        return User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true, 'email_verified_at' => now()]);
    }

    private function channel(User $user, ?string $phone = null): WhatsappInstance
    {
        $instance = WhatsappInstance::create([
            'organization_id' => $user->organization_id, 'name' => 'Existing', 'provider' => 'evolution_go',
            'instance_key' => (string) Str::uuid(), 'base_url' => 'http://evolution.test', 'api_key' => 'fake-token',
            'phone_number' => $phone, 'status' => 'connected', 'is_active' => true, 'settings' => ['driver' => 'evolution_go_native'],
        ]);
        $instance->update(['remote_instance_id' => 'remote-'.$instance->id]);

        return $instance;
    }
}
