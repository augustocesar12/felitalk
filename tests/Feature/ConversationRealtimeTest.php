<?php

namespace Tests\Feature;

use App\Events\ConversationChanged;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Services\WhatsApp\ConversationPermissionService;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConversationRealtimeTest extends TestCase
{
    use RefreshDatabase;

    public function test_realtime_event_contains_only_identifiers_and_uses_private_tenant_channels(): void
    {
        $event = new ConversationChanged(7, 21, 99, 'message.updated');
        $channels = $event->broadcastOn();

        $this->assertContainsOnlyInstancesOf(PrivateChannel::class, $channels);
        $this->assertSame([
            'private-organizations.7.conversations',
            'private-organizations.7.conversations.21',
        ], array_map(fn (PrivateChannel $channel): string => $channel->name, $channels));
        $this->assertSame('conversation.changed', $event->broadcastAs());
        $this->assertSame([
            'conversation_id' => 21,
            'message_id' => 99,
            'change' => 'message.updated',
        ], array_intersect_key($event->broadcastWith(), array_flip([
            'conversation_id',
            'message_id',
            'change',
        ])));
    }

    public function test_broadcast_authorization_rejects_a_user_from_another_organization(): void
    {
        config()->set('broadcasting.default', 'reverb');
        config()->set('broadcasting.connections.reverb.key', 'test-key');
        config()->set('broadcasting.connections.reverb.secret', 'test-secret');
        config()->set('broadcasting.connections.reverb.app_id', 'test-app');

        $organization = Organization::query()->create([
            'name' => 'Empresa A',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);
        $otherOrganization = Organization::query()->create([
            'name' => 'Empresa B',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $otherOrganization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
            'is_platform_admin' => false,
        ]);
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Atendimento',
            'slug' => 'atendimento',
            'is_active' => true,
        ]);
        $conversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'current_department_id' => $department->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
        ]);

        $this->assertFalse($user->fresh()->isSuperAdmin());
        $this->assertFalse(app(ConversationPermissionService::class)->canView($user->fresh(), $conversation));

        $response = $this->actingAs($user)->postJson('/broadcasting/auth', [
            'socket_id' => '123.456',
            'channel_name' => "private-organizations.{$organization->id}.conversations.{$conversation->id}",
        ]);

        $this->assertSame(403, $response->status(), $response->getContent());
    }
}
