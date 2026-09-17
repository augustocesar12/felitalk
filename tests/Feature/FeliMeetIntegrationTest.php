<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Meeting;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Messaging\OutboundMessageSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class FeliMeetIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_meeting_creation_is_hidden_and_blocked_without_entitlement(): void
    {
        [$conversation, $user] = $this->conversation();
        config()->set('felimeet.enabled', true);

        $this->actingAs($user)->get(route('conversations.show', $conversation))
            ->assertOk()->assertDontSee('Iniciar videochamada');
        $this->actingAs($user)->post(route('conversations.meetings.store', $conversation), [
            'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();
        $this->assertDatabaseCount('meetings', 0);
    }

    public function test_create_and_signed_webhook_are_idempotent(): void
    {
        [$conversation, $user] = $this->conversation(true);
        config()->set('felimeet.enabled', true);
        config()->set('felimeet.base_url', 'https://meet.example.test');
        config()->set('felimeet.client_id', 'test');
        config()->set('felimeet.client_secret', 'test-secret');
        config()->set('felimeet.webhook_secret', 'webhook-test-secret');
        Http::fake(['meet.example.test/api/v1/meetings' => Http::response([
            'meeting_id' => 'mtg_test', 'status' => 'waiting',
            'host_url' => 'https://meet.example.test/host',
        ])]);

        $key = (string) Str::uuid();
        $this->actingAs($user)->post(route('conversations.meetings.store', $conversation), [
            'idempotency_key' => $key,
        ])->assertRedirect();
        $this->actingAs($user)->post(route('conversations.meetings.store', $conversation), [
            'idempotency_key' => $key,
        ])->assertRedirect();
        $this->assertDatabaseCount('meetings', 1);
        Http::assertSentCount(1);
        $meeting = Meeting::firstOrFail();
        $this->assertSame('mtg_test', $meeting->remote_meeting_id);

        $body = json_encode([
            'event_id' => 'evt-one', 'event' => 'meeting.started',
            'meeting_id' => 'mtg_test', 'organization_id' => $conversation->organization_id,
            'external_reference' => 'conversation:'.$conversation->id,
            'occurred_at' => now()->toISOString(),
        ]);
        $timestamp = (string) now()->timestamp;
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_FELIMEET_TIMESTAMP' => $timestamp,
            'HTTP_X_FELIMEET_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, 'webhook-test-secret'),
        ];
        $this->call('POST', route('webhooks.felimeet'), [], [], [], $server, $body)->assertOk();
        $this->call('POST', route('webhooks.felimeet'), [], [], [], $server, $body)
            ->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('meeting_webhook_receipts', 1);
        $this->assertDatabaseHas('meetings', ['id' => $meeting->id, 'status' => 'active']);
        $this->assertDatabaseCount('conversation_events', 2);
    }

    public function test_guest_invite_uses_the_regular_outbound_message_sender(): void
    {
        [$conversation, $user] = $this->conversation(true);
        config()->set('felimeet.enabled', true);
        config()->set('felimeet.base_url', 'https://meet.example.test');
        config()->set('felimeet.client_id', 'test');
        config()->set('felimeet.client_secret', 'test-secret');
        Http::fake(['meet.example.test/api/v1/meetings' => Http::response([
            'meeting_id' => 'mtg_invite', 'status' => 'waiting',
            'host_url' => 'https://meet.example.test/host',
            'guest_url' => 'https://meet.example.test/guest',
        ])]);
        $this->mock(OutboundMessageSender::class)->shouldReceive('send')->once();

        $this->actingAs($user)->post(route('conversations.meetings.store', $conversation), [
            'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'body' => 'Entre na videochamada: https://meet.example.test/guest',
            'direction' => 'outbound',
        ]);
    }

    /** @return array{Conversation, User} */
    private function conversation(bool $enabled = false): array
    {
        $organization = Organization::create([
            'name' => 'Empresa', 'timezone' => 'America/Sao_Paulo', 'is_active' => true,
            'settings' => $enabled ? [
                'feature.felimeet.enabled' => true,
                'feature_entitlements' => ['felimeet' => true],
            ] : [],
        ]);
        $department = Department::create([
            'organization_id' => $organization->id, 'name' => 'Atendimento',
            'slug' => 'atendimento', 'is_default' => true, 'is_active' => true,
        ]);
        $instance = WhatsappInstance::create([
            'organization_id' => $organization->id, 'name' => 'WhatsApp', 'provider' => 'evolution_go',
            'instance_key' => 'main', 'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret', 'status' => 'connected', 'is_active' => true,
        ]);
        $contact = Contact::create([
            'organization_id' => $organization->id, 'name' => 'Cliente',
            'phone' => '5511999999999', 'contact_type' => 'parent',
        ]);
        $conversation = Conversation::create([
            'organization_id' => $organization->id, 'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id, 'current_department_id' => $department->id,
            'status' => 'waiting', 'priority' => 'normal', 'origin' => 'whatsapp',
        ]);
        $user = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN]);

        return [$conversation, $user];
    }
}
