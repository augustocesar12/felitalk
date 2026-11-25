<?php

namespace Tests\Feature;

use App\Events\ConversationChanged;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ConversationDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_soft_delete_a_conversation_without_removing_its_history(): void
    {
        config()->set('realtime.broadcast_enabled', true);
        Event::fake([ConversationChanged::class]);
        [$conversation, $admin] = $this->conversationAndUser(User::ROLE_ADMIN);

        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Mensagem preservada',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $this->actingAs($admin)
            ->delete(route('conversations.destroy', $conversation))
            ->assertRedirect(route('conversations.index'))
            ->assertSessionHas('success');

        $this->assertSoftDeleted('conversations', [
            'id' => $conversation->id,
            'deleted_by' => $admin->id,
        ]);
        $this->assertDatabaseHas('conversation_messages', ['id' => $message->id]);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'user_id' => $admin->id,
            'event_type' => 'conversation.deleted',
        ]);
        $this->actingAs($admin)->get(route('conversations.show', $conversation->id))->assertNotFound();
        Event::assertDispatched(ConversationChanged::class, fn (ConversationChanged $event) => $event->conversationId === $conversation->id && $event->change === 'conversation.deleted'
        );
    }

    public function test_attendant_cannot_delete_a_conversation(): void
    {
        [$conversation, $attendant] = $this->conversationAndUser(User::ROLE_ATTENDANT);

        $this->actingAs($attendant)
            ->delete(route('conversations.destroy', $conversation))
            ->assertForbidden();

        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'deleted_at' => null,
        ]);
    }

    public function test_delete_action_is_shown_only_to_authorized_users(): void
    {
        $this->withoutVite();
        [$conversation, $admin] = $this->conversationAndUser(User::ROLE_ADMIN);

        $this->actingAs($admin)
            ->get(route('conversations.show', $conversation))
            ->assertOk()
            ->assertSee('Excluir atendimento?')
            ->assertSee(route('conversations.destroy', $conversation), false);

        $attendant = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
            'is_active' => true,
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);
        $attendant->departments()->attach($conversation->current_department_id, [
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
            'is_active' => true,
        ]);

        $this->actingAs($attendant)
            ->get(route('conversations.show', $conversation))
            ->assertOk()
            ->assertDontSee('Excluir atendimento?');
    }

    public function test_department_responsible_can_delete_a_visible_conversation(): void
    {
        Event::fake([ConversationChanged::class]);
        [$conversation, $responsible] = $this->conversationAndUser(User::ROLE_RESPONSIBLE);
        $responsible->departments()->attach($conversation->current_department_id, [
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_RESPONSIBLE,
            'is_active' => true,
        ]);

        $this->actingAs($responsible)
            ->delete(route('conversations.destroy', $conversation))
            ->assertRedirect(route('conversations.index'));

        $this->assertSoftDeleted('conversations', ['id' => $conversation->id]);
    }

    public function test_admin_can_find_and_restore_deleted_conversation(): void
    {
        $this->withoutVite();
        [$conversation, $admin] = $this->conversationAndUser(User::ROLE_ADMIN);
        $conversation->forceFill(['deleted_by' => $admin->id])->save();
        $conversation->delete();

        $this->actingAs($admin)->get(route('conversations.deleted'))
            ->assertOk()->assertSee($conversation->contact->name)
            ->assertSee(route('conversations.restore', $conversation->id), false);

        $this->actingAs($admin)->post(route('conversations.restore', $conversation->id))
            ->assertRedirect(route('conversations.show', $conversation->id));

        $this->assertDatabaseHas('conversations', ['id' => $conversation->id, 'deleted_at' => null, 'deleted_by' => null]);
        $this->assertDatabaseHas('conversation_events', ['conversation_id' => $conversation->id, 'event_type' => 'conversation.restored']);
    }

    public function test_attendant_can_find_deleted_contact_but_cannot_restore_it(): void
    {
        $this->withoutVite();
        [$conversation, $admin] = $this->conversationAndUser(User::ROLE_ADMIN);
        $conversation->contact->update(['name' => 'Contato recuperável']);
        $conversation->delete();
        [$otherConversation] = $this->conversationAndUser(User::ROLE_ADMIN);
        $otherConversation->contact->update(['name' => 'Contato de outro tenant']);
        $otherConversation->delete();

        $this->actingAs($admin)->post(route('conversations.restore', $otherConversation->id))->assertNotFound();

        $attendant = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
            'is_active' => true,
        ]);
        $this->actingAs($attendant)->get(route('conversations.index', ['search' => 'recuperável']))
            ->assertOk()
            ->assertSee('Contato recuperável')
            ->assertSee('Atendimentos excluídos')
            ->assertSee(route('conversations.deleted', ['search' => 'recuperável']), false)
            ->assertDontSee('Contato de outro tenant');
        $this->actingAs($attendant)->get(route('conversations.deleted', ['search' => 'recuperável']))
            ->assertOk()
            ->assertSee('Contato recuperável')
            ->assertDontSee('Contato de outro tenant')
            ->assertDontSee(route('conversations.restore', $conversation->id), false);
        $this->actingAs($attendant)->get(route('conversations.deleted', ['search' => 'outro tenant']))
            ->assertOk()->assertDontSee('Contato de outro tenant');
        $this->actingAs($attendant)->post(route('conversations.restore', $conversation->id))->assertForbidden();
    }

    public function test_viewer_cannot_access_deleted_conversations(): void
    {
        [$conversation] = $this->conversationAndUser(User::ROLE_ADMIN);
        $conversation->delete();
        $viewer = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_VIEWER,
            'is_active' => true,
        ]);

        $this->actingAs($viewer)->get(route('conversations.deleted'))->assertForbidden();
        $this->actingAs($viewer)->post(route('conversations.restore', $conversation->id))->assertForbidden();
    }

    public function test_active_department_below_inactive_parent_appears_in_transfer(): void
    {
        $this->withoutVite();
        [$conversation, $admin] = $this->conversationAndUser(User::ROLE_ADMIN);
        $parent = Department::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => 'Pai inativo',
            'slug' => 'pai-inativo',
            'is_active' => false,
        ]);
        $child = Department::query()->create([
            'organization_id' => $conversation->organization_id,
            'parent_department_id' => $parent->id,
            'name' => 'Destino ativo',
            'slug' => 'destino-ativo',
            'is_active' => true,
        ]);

        $this->actingAs($admin)->get(route('conversations.show', $conversation))
            ->assertOk()
            ->assertSee('value="'.$child->id.'"', false)
            ->assertDontSee('Pai inativo');

        $this->actingAs($admin)->post(route('conversations.transfer-department', $conversation), [
            'department_id' => $parent->id,
        ])->assertSessionHasErrors('department_id');
        $this->assertSame($conversation->current_department_id, $conversation->fresh()->current_department_id);
    }

    /** @return array{Conversation, User} */
    private function conversationAndUser(string $role): array
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa de teste',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Atendimento',
            'slug' => 'atendimento',
            'is_active' => true,
        ]);
        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'WhatsApp',
            'provider' => 'evolution_go',
            'instance_key' => 'deletion-test',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret',
            'status' => 'connected',
            'is_active' => true,
        ]);
        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Cliente',
            'phone' => '5511999999999',
        ]);
        $conversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => $role,
            'is_active' => true,
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);

        return [$conversation, $user];
    }
}
