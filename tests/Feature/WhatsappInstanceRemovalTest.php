<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\OnboardingEvent;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Onboarding\OnboardingManager;
use App\Services\WhatsApp\EvolutionGoConnectionStateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WhatsappInstanceRemovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.evolution_go.base_url', 'http://evolution.test');
        config()->set('services.evolution_go.global_api_key', 'fake-global');
        config()->set('services.evolution_go.webhook_secret', 'fake-global-secret');
        Http::preventStrayRequests();
    }

    #[DataProvider('providers')]
    public function test_removal_is_idempotent_preserves_history_and_never_logs_out_provider(string $provider): void
    {
        $user = $this->admin();
        $channel = $this->channel($user, $provider);
        $contact = Contact::create(['organization_id' => $user->organization_id, 'name' => 'Contact', 'phone' => '5511888887777']);
        $department = Department::create(['organization_id' => $user->organization_id, 'name' => 'Support', 'slug' => 'support']);
        $conversation = Conversation::create([
            'organization_id' => $user->organization_id, 'contact_id' => $contact->id,
            'current_department_id' => $department->id, 'whatsapp_instance_id' => $channel->id,
            'status' => 'waiting', 'metadata' => ['channel_phone_number' => $channel->phone_number],
        ]);
        $message = ConversationMessage::create([
            'organization_id' => $user->organization_id, 'conversation_id' => $conversation->id,
            'whatsapp_instance_id' => $channel->id, 'direction' => 'inbound', 'sender_type' => 'contact',
            'message_type' => 'text', 'body' => 'Preserve', 'status' => 'received',
        ]);
        $metadata = $conversation->metadata;
        $settings = $channel->settings;
        $key = $channel->instance_key;
        $this->actingAs($user);
        foreach ([1, 2] as $attempt) {
            $this->delete(route('settings.whatsapp-instances.destroy', $channel), ['confirmation' => 'remove'])
                ->assertRedirect(route('settings.whatsapp-instances.index'))->assertSessionHas('success');
        }
        $channel->refresh();
        $this->assertFalse($channel->is_active);
        $this->assertFalse($channel->canSendOutboundMessages());
        $this->assertSame('connected', $channel->status); // No fabricated provider logout.
        $this->assertSame('fake-token', $channel->api_key);
        $this->assertSame($key, $channel->instance_key);
        $this->assertSame('remote-1', $channel->remote_instance_id);
        $this->assertSame($settings, $channel->settings);
        $this->assertNotNull($conversation->fresh());
        $this->assertSame($metadata, $conversation->fresh()->metadata);
        $this->assertNotNull($message->fresh());
        $this->assertSame($channel->id, $message->fresh()->whatsapp_instance_id);
        $this->assertSame(1, OnboardingEvent::where('type', 'onboarding.channel_removed')->count());
        $this->get(route('settings.whatsapp-instances.index'))->assertOk()->assertDontSee($channel->name);
        Http::assertNothingSent();
    }

    public static function providers(): array
    {
        return [['evolution_go'], ['whatsapp_cloud_api']];
    }

    public function test_removal_requires_confirmation_and_rejects_arbitrary_return_urls(): void
    {
        $user = $this->admin();
        $channel = $this->channel($user);
        $this->actingAs($user)->deleteJson(route('settings.whatsapp-instances.destroy', $channel))
            ->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $this->deleteJson(route('settings.whatsapp-instances.destroy', $channel), [
            'confirmation' => 'remove', 'return_to' => 'https://other.test',
        ])->assertUnprocessable()->assertJsonValidationErrors('return_to');
        $this->assertTrue($channel->fresh()->is_active);
        Http::assertNothingSent();
    }

    public function test_cross_tenant_and_non_manager_removal_are_forbidden(): void
    {
        $owner = $this->admin();
        $channel = $this->channel($owner);
        $foreignAdmin = $this->admin();
        $this->actingAs($foreignAdmin)->deleteJson(route('settings.whatsapp-instances.destroy', $channel), ['confirmation' => 'remove'])->assertForbidden();
        $owner->update(['role' => User::ROLE_ATTENDANT]);
        $this->actingAs($owner)->deleteJson(route('settings.whatsapp-instances.destroy', $channel), ['confirmation' => 'remove'])->assertForbidden();
        $this->assertTrue($channel->fresh()->is_active);
        $this->assertSame(0, OnboardingEvent::where('type', 'onboarding.channel_removed')->count());
        Http::assertNothingSent();
    }

    public function test_connection_in_progress_prevents_removal(): void
    {
        $user = $this->admin();
        $channel = $this->channel($user);
        $lock = Cache::lock('whatsapp-onboarding:'.$user->organization_id, 300);
        $this->assertTrue($lock->get());
        try {
            $this->actingAs($user)->deleteJson(route('settings.whatsapp-instances.destroy', $channel), ['confirmation' => 'remove'])
                ->assertConflict()->assertJsonPath('code', 'connection_in_progress');
            $this->assertTrue($channel->fresh()->is_active);
        } finally {
            $lock->release();
        }
        Http::assertNothingSent();
    }

    public function test_onboarding_only_lists_active_own_channels_and_exposes_add_reconnect_and_remove(): void
    {
        $user = $this->admin();
        $active = $this->channel($user);
        $active->update(['status' => 'disconnected']);
        $inactive = $this->channel($user);
        $inactive->update(['is_active' => false]);
        $foreign = $this->channel($this->admin());
        app(OnboardingManager::class)->state($user->organization)->update(['current_step' => 'channel', 'status' => 'in_progress', 'started_at' => now()]);
        $response = $this->actingAs($user)->get(route('onboarding.show'))->assertOk()
            ->assertViewHas('instances', fn ($instances) => $instances->pluck('id')->all() === [$active->id])
            ->assertViewHas('state', fn ($state) => $state->current_step === 'channel');
        preg_match_all('/Channel [A-Za-z0-9]+/', $response->getContent(), $matches);
        $this->assertSame([$active->name], array_values(array_unique($matches[0])));
        $response
            ->assertSee('Adicionar canal por QR Code')->assertSee('data-connection-intent="add"', false)
            ->assertSee('data-connection-intent="reconnect"', false)->assertSee('Remover canal')
            ->assertSee(route('settings.whatsapp-instances.destroy', $active), false)
            ->assertSee('name="return_to" value="onboarding"', false);
        $this->delete(route('settings.whatsapp-instances.destroy', $active), ['confirmation' => 'remove', 'return_to' => 'onboarding'])
            ->assertRedirect(route('onboarding.show'));
        $this->get(route('onboarding.show'))->assertOk()->assertDontSee($active->name);
        Http::assertNothingSent();
    }

    public function test_removed_channel_cannot_be_reconnected_or_polled(): void
    {
        $user = $this->admin();
        $channel = $this->channel($user);
        $this->actingAs($user)->delete(route('settings.whatsapp-instances.destroy', $channel), ['confirmation' => 'remove']);
        $this->postJson(route('onboarding.whatsapp.connect'), ['mode' => 'qr', 'intent' => 'reconnect', 'instance_id' => $channel->id])->assertNotFound();
        $this->getJson(route('onboarding.whatsapp.status', ['instance_id' => $channel->id]))->assertNotFound();
        $this->assertFalse($channel->fresh()->is_active);
        Http::assertNothingSent();
    }

    public function test_authenticated_callbacks_to_removed_channel_are_acknowledged_without_processing(): void
    {
        $user = $this->admin();
        $channel = $this->channel($user);
        $secret = str_repeat('a', 40);
        $channel->update(['settings' => ['driver' => 'evolution_go_native', 'onboarding_webhook_secret' => Crypt::encryptString($secret)]]);
        $this->actingAs($user)->delete(route('settings.whatsapp-instances.destroy', $channel), ['confirmation' => 'remove']);
        $url = route('webhooks.evolution-go.instance', ['instance' => $channel->id, 'secret' => $secret]);
        foreach (['Connected', 'messages.upsert'] as $event) {
            $this->postJson($url, ['event' => $event, 'instanceId' => 'remote-1'], ['X-Webhook-Secret' => 'fake-global-secret'])->assertOk()
                ->assertJsonPath('ignored', true)->assertJsonPath('reason', 'instance_inactive');
        }
        $this->assertFalse($channel->fresh()->is_active);
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('conversation_messages', 0);
        Http::assertNothingSent();
    }

    public function test_late_provider_observation_does_not_overwrite_a_removed_channel(): void
    {
        $channel = $this->channel($this->admin());
        $channel->update(['status' => 'error']);
        Http::fake(['http://evolution.test/instance/info/*' => function () use ($channel) {
            WhatsappInstance::whereKey($channel->id)->update(['is_active' => false]);

            return Http::response(['data' => ['jid' => '5511999998598@s.whatsapp.net']]);
        }]);
        app(EvolutionGoConnectionStateService::class)->markConnected($channel);
        $channel->refresh();
        $this->assertFalse($channel->is_active);
        $this->assertSame('error', $channel->status);
        $this->assertArrayNotHasKey('evolution_connected_phone_number', $channel->settings);
    }

    private function admin(): User
    {
        $organization = Organization::create(['name' => 'Tenant', 'plan' => Organization::PLAN_ESSENTIAL, 'licensing_status' => 'licensed', 'is_active' => true]);
        $organization->update(['licensing_external_id' => (string) Str::uuid()]);
        $entitlements = ['conversations' => true, 'evolution' => true, 'whatsapp_meta' => true];
        OrganizationLicense::create([
            'organization_id' => $organization->id, 'credentials' => ['client_id' => 'fake', 'client_secret' => 'fake'],
            'erpro_tenant_id' => $organization->licensing_external_id,
            'snapshot' => ['valid' => true, 'status' => 'licensed', 'entitlements' => $entitlements, 'modules' => array_keys($entitlements)],
            'checked_at' => now(), 'last_check_attempt_at' => now(), 'last_validated_at' => now(), 'valid_until' => now()->addHour(),
        ]);

        return User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true, 'email_verified_at' => now()]);
    }

    private function channel(User $owner, string $provider = 'evolution_go'): WhatsappInstance
    {
        return WhatsappInstance::create([
            'organization_id' => $owner->organization_id, 'name' => 'Channel '.Str::random(12), 'provider' => $provider,
            'instance_key' => (string) Str::uuid(), 'remote_instance_id' => 'remote-1', 'phone_number' => '5511999991609',
            'base_url' => 'http://evolution.test', 'api_key' => 'fake-token', 'is_active' => true, 'status' => 'connected',
            'settings' => ['driver' => 'evolution_go_native'],
        ]);
    }
}
