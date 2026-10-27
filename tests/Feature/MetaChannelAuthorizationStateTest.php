<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\WhatsAppCloudApiService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MetaChannelAuthorizationStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_read_only_provider_probe_marks_attention_and_preserves_channel_credentials(): void
    {
        [$channel] = $this->fixture();
        $settings = $channel->settings;
        Http::preventStrayRequests();
        Http::fake(['*/222*' => Http::response($this->denied(), 400)]);
        $result = app(WhatsAppCloudApiService::class)->testInstanceConnection($channel);
        $this->assertFalse($result['ok']);
        $this->assertSame('error', $channel->fresh()->status);
        $this->assertSame('meta_asset_access_denied', $channel->fresh()->provisioning_error);
        $this->assertSame($settings, $channel->fresh()->settings);
        $this->assertSame('5511999998598', $channel->fresh()->phone_number);
        $this->assertTrue($channel->fresh()->is_active);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_provider_refusal_on_send_marks_attention_without_retry(): void
    {
        [$channel] = $this->fixture();
        app(TenantContext::class)->set($channel->organization);
        Http::preventStrayRequests();
        Http::fake(['*/222/messages' => Http::response($this->denied(), 400)]);
        $result = app(WhatsAppCloudApiService::class)->sendText($channel, '5511999990000', 'Synthetic test');
        $this->assertFalse($result['ok']);
        $this->assertNull($result['external_message_id']);
        $this->assertSame('error', $channel->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_late_failure_cannot_invalidate_new_consent(): void
    {
        [$channel] = $this->fixture();
        Http::fake(['*/222*' => function () use ($channel) {
            $current = $channel->fresh();
            $settings = $current->settings;
            $settings['cloud_api_access_token'] = 'enc::'.Crypt::encryptString('new-private-token');
            $current->update(['settings' => $settings, 'status' => 'connected']);

            return Http::response($this->denied(), 400);
        }]);
        app(WhatsAppCloudApiService::class)->testInstanceConnection($channel);
        $this->assertSame('connected', $channel->fresh()->status);
        $this->assertSame('new-private-token', $channel->fresh()->cloudApiAccessToken());
    }

    public function test_late_failure_cannot_reactivate_or_modify_removed_channel(): void
    {
        [$channel] = $this->fixture();
        Http::fake(['*/222*' => function () use ($channel) {
            $channel->fresh()->update(['is_active' => false, 'status' => 'disconnected']);

            return Http::response($this->denied(), 400);
        }]);
        app(WhatsAppCloudApiService::class)->testInstanceConnection($channel);
        $this->assertFalse($channel->fresh()->is_active);
        $this->assertSame('disconnected', $channel->fresh()->status);
    }

    #[DataProvider('otherFailures')]
    public function test_other_provider_failures_do_not_invalidate_channel(int $status, array $body): void
    {
        [$channel] = $this->fixture();
        Http::fake(['*/222*' => Http::response($body, $status)]);
        app(WhatsAppCloudApiService::class)->testInstanceConnection($channel);
        $this->assertSame('connected', $channel->fresh()->status);
    }

    public static function otherFailures(): array
    {
        return [[500, ['error' => ['code' => 2]]], [429, ['error' => ['code' => 4]]], [400, ['error' => ['code' => 100, 'error_subcode' => 1]]]];
    }

    public function test_new_panel_conversation_reports_meta_failure_without_rebinding_old_history(): void
    {
        [$channel, $user] = $this->fixture();
        $department = Department::create(['organization_id' => $channel->organization_id, 'name' => 'Support', 'slug' => 'support', 'is_active' => true, 'is_default' => true]);
        $contact = Contact::create(['organization_id' => $channel->organization_id, 'name' => 'Contact', 'phone' => '5511999990000', 'is_active' => true]);
        $old = WhatsappInstance::create(['organization_id' => $channel->organization_id, 'name' => 'Old', 'provider' => 'evolution_go', 'instance_key' => 'old', 'base_url' => 'http://evolution.test', 'phone_number' => '5511999991609', 'is_active' => false, 'status' => 'disconnected', 'api_key' => '', 'settings' => []]);
        $history = Conversation::create(['organization_id' => $channel->organization_id, 'contact_id' => $contact->id, 'current_department_id' => $department->id, 'whatsapp_instance_id' => $old->id, 'metadata' => ['channel_phone_number' => '5511999991609'], 'status' => 'open']);
        Http::preventStrayRequests();
        Http::fake(['*/222/messages' => Http::response($this->denied(), 400)]);
        $this->actingAs($user)->post('/conversations/start', ['whatsapp_instance_id' => $channel->id, 'department_id' => $department->id, 'contact_id' => $contact->id, 'body' => 'Synthetic test'])->assertRedirect();
        $message = ConversationMessage::sole();
        $this->assertSame('failed', $message->status);
        $this->assertSame($channel->id, $message->whatsapp_instance_id);
        $this->assertStringContainsString('Meta WhatsApp Cloud API', json_encode($message->payload));
        $this->assertStringNotContainsString('Evolution Go', json_encode($message->payload));
        $this->assertSame($old->id, $history->fresh()->whatsapp_instance_id);
        $this->assertSame('5511999991609', $history->fresh()->metadata['channel_phone_number']);
        Http::assertSentCount(1);
    }

    private function denied(): array
    {
        return ['error' => ['code' => 100, 'error_subcode' => 33, 'message' => 'Unsupported post request']];
    }

    private function fixture(): array
    {
        $organization = Organization::create(['name' => 'Tenant', 'is_active' => true, 'plan' => Organization::PLAN_ESSENTIAL, 'licensing_status' => 'licensed', 'licensing_external_id' => (string) Str::uuid()]);
        OrganizationLicense::create(['organization_id' => $organization->id, 'erpro_tenant_id' => $organization->licensing_external_id, 'credentials' => ['client_id' => 'fake', 'client_secret' => 'fake'], 'checked_at' => now(), 'last_check_attempt_at' => now(), 'last_validated_at' => now(), 'valid_until' => now()->addHour(), 'snapshot' => ['valid' => true, 'status' => 'licensed', 'entitlements' => ['conversations' => true, 'whatsapp_meta' => true], 'modules' => ['conversations', 'whatsapp_meta']]]);
        $user = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'email_verified_at' => now(), 'is_active' => true]);
        $channel = WhatsappInstance::create(['organization_id' => $organization->id, 'name' => 'Meta', 'provider' => 'whatsapp_cloud_api', 'instance_key' => 'meta-test', 'base_url' => 'https://graph.facebook.com', 'api_key' => '', 'phone_number' => '5511999998598', 'status' => 'connected', 'is_active' => true, 'settings' => ['cloud_api_phone_number_id' => '222', 'cloud_api_version' => 'v23.0', 'cloud_api_access_token' => 'enc::'.Crypt::encryptString('private-token')]]);

        return [$channel, $user];
    }
}
