<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlatformConversationCleanupTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_admin_previews_and_hides_only_old_conversations_of_selected_company(): void
    {
        $this->withoutVite();
        $operator = User::factory()->create(['organization_id' => null, 'is_active' => true, 'is_platform_admin' => true]);
        $organization = $this->organization('Cliente A');
        $other = $this->organization('Cliente B');
        $old = $this->conversation($organization, '2026-10-01 12:00:00');
        $new = $this->conversation($organization, '2026-11-01 12:00:00');
        $otherOld = $this->conversation($other, '2026-10-01 12:00:00');
        $message = $this->message($old, '2026-10-02 12:00:00');
        $this->message($new, '2026-11-01 12:00:00');

        $preview = $this->actingAs($operator)->get(route('platform.organizations.conversations.cleanup.preview', [
            $organization, 'cutoff_date' => '2026-10-31',
        ]));
        $preview->assertOk()->assertSee('Atendimentos elegíveis:')->assertSee('value="1"', false);

        $this->post(route('platform.organizations.conversations.cleanup.execute', $organization), [
            'cutoff_date' => '2026-10-31',
            'expected_count' => 1,
            'organization_name' => $organization->name,
            'current_password' => 'password',
        ])->assertRedirect(route('platform.organization', $organization))->assertSessionHas('success');

        $this->assertSoftDeleted('conversations', ['id' => $old->id, 'status' => 'closed', 'deleted_by' => $operator->id]);
        $this->assertDatabaseHas('conversations', ['id' => $new->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('conversations', ['id' => $otherOld->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('conversation_messages', ['id' => $message->id]);
        $this->assertDatabaseHas('conversation_events', ['conversation_id' => $old->id, 'event_type' => 'conversation.closed']);
        $this->assertDatabaseHas('conversation_events', ['conversation_id' => $old->id, 'event_type' => 'conversation.deleted']);
        $this->assertDatabaseHas('platform_audit_logs', ['organization_id' => $organization->id, 'actor_id' => $operator->id, 'action' => 'conversations.legacy_cleanup']);
        $this->assertDatabaseCount('conversation_messages', 2);
    }

    public function test_pending_outbound_and_recent_message_exclude_old_conversations(): void
    {
        $operator = User::factory()->create(['organization_id' => null, 'is_active' => true, 'is_platform_admin' => true]);
        $organization = $this->organization('Cliente A');
        $pending = $this->conversation($organization, '2026-10-01 12:00:00');
        $recent = $this->conversation($organization, '2026-10-01 12:00:00');
        $this->message($pending, '2026-10-02 12:00:00', 'outbound', 'pending');
        $this->message($recent, '2026-11-01 12:00:00');
        DB::table('conversations')->where('id', $recent->id)->update(['last_message_at' => '2026-10-02 12:00:00']);

        $this->actingAs($operator)->post(route('platform.organizations.conversations.cleanup.execute', $organization), [
            'cutoff_date' => '2026-10-31', 'expected_count' => 1,
            'organization_name' => $organization->name, 'current_password' => 'password',
        ])->assertSessionHasErrors('expected_count');

        $this->assertDatabaseHas('conversations', ['id' => $pending->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('conversations', ['id' => $recent->id, 'deleted_at' => null]);
    }

    public function test_tenant_admin_cannot_preview_or_execute_cleanup(): void
    {
        $organization = $this->organization('Cliente A');
        $tenantAdmin = User::factory()->create(['organization_id' => $organization->id, 'is_active' => true, 'role' => 'admin']);
        $this->actingAs($tenantAdmin)->get(route('platform.organizations.conversations.cleanup.preview', [
            $organization, 'cutoff_date' => '2026-10-31',
        ]))->assertForbidden();
        $this->post(route('platform.organizations.conversations.cleanup.execute', $organization), [
            'cutoff_date' => '2026-10-31', 'expected_count' => 1,
            'organization_name' => $organization->name, 'current_password' => 'password',
        ])->assertForbidden();
    }

    private function organization(string $name): Organization
    {
        return Organization::create(['name' => $name, 'timezone' => 'America/Sao_Paulo', 'is_active' => true, 'plan' => 'pro']);
    }

    private function conversation(Organization $organization, string $createdAt): Conversation
    {
        $department = Department::create(['organization_id' => $organization->id, 'name' => 'Atendimento', 'slug' => uniqid('dep'), 'is_default' => true, 'is_active' => true]);
        $contact = Contact::create(['organization_id' => $organization->id, 'name' => 'Contato', 'phone' => '5511'.random_int(100000000, 999999999), 'is_active' => true]);
        $conversation = Conversation::create([
            'organization_id' => $organization->id, 'contact_id' => $contact->id,
            'current_department_id' => $department->id, 'status' => 'waiting', 'origin' => 'whatsapp',
        ]);
        DB::table('conversations')->where('id', $conversation->id)->update([
            'created_at' => $createdAt, 'last_message_at' => $createdAt,
        ]);

        return $conversation->fresh();
    }

    private function message(Conversation $conversation, string $createdAt, string $direction = 'inbound', string $status = 'received'): ConversationMessage
    {
        $message = ConversationMessage::create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'direction' => $direction, 'sender_type' => $direction === 'inbound' ? 'contact' : 'system',
            'message_type' => 'text', 'body' => 'Mensagem de teste', 'status' => $status,
        ]);
        DB::table('conversation_messages')->where('id', $message->id)->update(['created_at' => $createdAt]);
        DB::table('conversations')->where('id', $conversation->id)->update(['last_message_at' => $createdAt]);

        return $message;
    }
}
