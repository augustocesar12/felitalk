<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationChange;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AttendanceAlertsTest extends TestCase
{
    use RefreshDatabase;

    public function test_attendance_poll_returns_only_authorized_generic_inbound_events(): void
    {
        [$organization, $user, $conversation] = $this->fixture();
        [, $foreignUser, $foreignConversation] = $this->fixture();
        $baseline = $this->actingAs($user)->getJson(route('notifications.poll'))->assertOk()->assertJsonCount(0, 'attendance.events')->json('attendance.cursor');
        $message = $this->message($conversation, 'inbound', 'contact');
        $this->message($conversation, 'outbound', 'attendant');
        $this->message($foreignConversation, 'inbound', 'contact');
        $response = $this->actingAs($user)->getJson(route('notifications.poll', ['attendance_cursor' => $baseline]))
            ->assertOk()->assertJsonCount(1, 'attendance.events')
            ->assertJsonPath('attendance.events.0.id', 'attendance-message-'.$message->id)
            ->assertJsonPath('attendance.events.0.category', 'mensagem')
            ->assertDontSee('CONTEUDO-SINTETICO');
        $cursor = $response->json('attendance.cursor');
        $this->getJson(route('notifications.poll', ['attendance_cursor' => $cursor]))->assertOk()->assertJsonCount(0, 'attendance.events');
        $this->actingAs($foreignUser)->getJson(route('notifications.poll'))->assertOk()->assertJsonCount(0, 'attendance.events');
        $viewer = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_VIEWER, 'is_active' => true]);
        $this->actingAs($viewer)->getJson(route('notifications.poll', ['attendance_cursor' => $baseline]))->assertOk()->assertJsonCount(0, 'attendance.events');
    }

    public function test_recent_authorized_message_is_not_lost_when_conversation_has_been_read(): void
    {
        [, $user, $conversation] = $this->fixture();
        $cursor = $this->actingAs($user)->getJson(route('notifications.poll'))->assertOk()->json('attendance.cursor');
        $message = $this->message($conversation, 'inbound', 'contact');
        $conversation->forceFill(['unread_count' => 0])->save();

        $this->getJson(route('notifications.poll', ['attendance_cursor' => $cursor]))
            ->assertOk()
            ->assertJsonCount(1, 'attendance.events')
            ->assertJsonPath('attendance.events.0.id', 'attendance-message-'.$message->id);
    }

    public function test_attendant_can_access_personal_notification_settings(): void
    {
        [$organization] = $this->fixture();
        $user = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ATTENDANT, 'is_active' => true]);
        $this->get(route('settings.notifications.edit'))->assertRedirect();
        $this->actingAs($user)->get(route('settings.notifications.edit'))
            ->assertOk()
            ->assertSee('id="attendanceSoundTone"', false);
        $this->get(route('profile.edit'))->assertOk()->assertDontSee('id="attendanceSoundTone"', false);
    }

    public function test_notification_inbox_shows_existing_unread_messages_without_a_cursor_and_clears_after_reading(): void
    {
        [, $user, $conversation] = $this->fixture();
        [, , $foreignConversation] = $this->fixture();
        $conversation->forceFill(['unread_count' => 3])->save();
        $foreignConversation->forceFill(['unread_count' => 20])->save();

        $this->actingAs($user)->getJson(route('notifications.poll'))
            ->assertOk()
            ->assertJsonPath('unread_count', 0)
            ->assertJsonPath('attendance_inbox.unread_count', 3)
            ->assertJsonCount(1, 'attendance_inbox.items')
            ->assertJsonPath('attendance_inbox.items.0.url', route('conversations.show', $conversation))
            ->assertJsonCount(0, 'attendance.events');

        $this->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('Mensagens não lidas (3)')
            ->assertSee('id="portalNotificationsBadge"', false);

        $conversation->forceFill(['unread_count' => 0])->save();
        $this->getJson(route('notifications.poll'))
            ->assertOk()
            ->assertJsonPath('attendance_inbox.unread_count', 0)
            ->assertJsonCount(0, 'attendance_inbox.items');
    }

    public function test_notification_inbox_respects_reply_permissions_and_closed_state(): void
    {
        [$organization, , $conversation] = $this->fixture();
        $attendant = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ATTENDANT, 'is_active' => true]);
        $this->actingAs($attendant)->getJson(route('notifications.poll'))
            ->assertOk()
            ->assertJsonPath('attendance_inbox.unread_count', 0);

        $conversation->forceFill(['assigned_user_id' => $attendant->id, 'unread_count' => 2])->save();
        $this->getJson(route('notifications.poll'))
            ->assertOk()
            ->assertJsonPath('attendance_inbox.unread_count', 2)
            ->assertJsonCount(1, 'attendance_inbox.items');

        $conversation->forceFill(['status' => 'closed'])->save();
        $this->getJson(route('notifications.poll'))
            ->assertOk()
            ->assertJsonPath('attendance_inbox.unread_count', 0)
            ->assertJsonCount(0, 'attendance_inbox.items');

        $viewer = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_VIEWER, 'is_active' => true]);
        $conversation->forceFill(['assigned_user_id' => $viewer->id, 'status' => 'open'])->save();
        $this->actingAs($viewer)->getJson(route('notifications.poll'))
            ->assertOk()
            ->assertJsonPath('attendance_inbox.unread_count', 0)
            ->assertJsonCount(0, 'attendance_inbox.items');
    }

    private function fixture(): array
    {
        $organization = Organization::create(['name' => 'Empresa '.Str::random(6), 'plan' => 'pro', 'is_active' => true,
            'timezone' => 'America/Sao_Paulo', 'settings' => ['feature_entitlements' => ['attendance' => true]]]);
        $department = Department::create(['organization_id' => $organization->id, 'name' => 'Atendimento', 'slug' => 'atendimento', 'is_active' => true]);
        $instance = WhatsappInstance::create(['organization_id' => $organization->id, 'name' => 'Canal', 'provider' => 'evolution_go',
            'instance_key' => Str::uuid()->toString(), 'base_url' => 'https://example.test', 'api_key' => 'test', 'status' => 'connected', 'is_active' => true]);
        $contact = Contact::create(['organization_id' => $organization->id, 'name' => 'Contato', 'phone' => '5511999999999']);
        $conversation = Conversation::create(['organization_id' => $organization->id, 'current_department_id' => $department->id,
            'contact_id' => $contact->id, 'whatsapp_instance_id' => $instance->id, 'status' => 'waiting', 'origin' => 'whatsapp', 'unread_count' => 1]);
        $user = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);

        return [$organization, $user, $conversation];
    }

    private function message(Conversation $conversation, string $direction, string $sender): ConversationMessage
    {
        $message = ConversationMessage::create(['organization_id' => $conversation->organization_id, 'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id, 'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => $direction, 'sender_type' => $sender, 'message_type' => 'text', 'body' => 'CONTEUDO-SINTETICO', 'status' => 'sent']);
        ConversationChange::query()->create(['organization_id' => $conversation->organization_id, 'conversation_id' => $conversation->id,
            'message_id' => $message->id, 'change' => 'message.created']);

        return $message;
    }
}
