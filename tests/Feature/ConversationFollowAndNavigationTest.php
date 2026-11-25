<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConversationFollowAndNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_follow_a_conversation_or_visible_message_and_filter_personally(): void
    {
        [$conversation, $user] = $this->fixture('Cliente acompanhado');
        $message = $this->message($conversation, 'Retorno importante');

        $this->actingAs($user)->postJson(route('conversations.follow.store', $conversation), [
            'message_id' => $message->id,
        ])->assertOk()
            ->assertJsonPath('followed', true)
            ->assertJsonPath('message_id', $message->id);

        $this->assertDatabaseHas('conversation_follows', [
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
            'conversation_message_id' => $message->id,
        ]);
        $this->postJson(route('conversations.follow.store', $conversation), [
            'message_id' => $message->id,
        ])->assertOk();
        $this->assertDatabaseCount('conversation_follows', 1);

        $otherUser = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);
        [$otherConversation] = $this->fixture('Acompanhamento de outro usuário', $conversation->organization, $conversation->currentDepartment);
        $this->actingAs($otherUser)->postJson(route('conversations.follow.store', $otherConversation))->assertOk();

        $this->actingAs($user)->get(route('conversations.index', ['filter' => 'followed']))
            ->assertOk()
            ->assertViewHas('stats', fn ($stats) => $stats['all'] === 2 && $stats['followed'] === 1)
            ->assertViewHas('conversations', fn ($items) => $items->count() === 1
                && $items->first()->is($conversation));

        $this->deleteJson(route('conversations.follow.destroy', $conversation))
            ->assertOk()
            ->assertJsonPath('followed', false);
        $this->assertDatabaseMissing('conversation_follows', [
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
        ]);
    }

    public function test_follow_rejects_a_message_from_another_tenant(): void
    {
        [$conversation, $user] = $this->fixture('Tenant principal');
        [$foreignConversation] = $this->fixture('Outro tenant');
        $foreignMessage = $this->message($foreignConversation, 'Mensagem privada');

        $this->actingAs($user)->postJson(route('conversations.follow.store', $conversation), [
            'message_id' => $foreignMessage->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('message_id');

        $this->assertDatabaseCount('conversation_follows', 0);
    }

    public function test_workspace_loads_every_conversation_in_pages_instead_of_limiting_to_twelve(): void
    {
        [$conversation, $user] = $this->fixture('Conversa principal');
        foreach (range(1, 45) as $index) {
            $copy = $conversation->replicate();
            $copy->last_message = 'Conversa '.$index;
            $copy->last_message_at = now()->subSeconds($index);
            $copy->saveQuietly();
        }

        $this->actingAs($user)->get(route('conversations.show', $conversation))
            ->assertOk()
            ->assertViewHas('conversations', fn ($items) => $items->count() === 20 && $items->total() === 46)
            ->assertSee('data-infinite="1"', false)
            ->assertSee('data-next-page="2"', false)
            ->assertSee('Carregar mais conversas');

        $this->getJson(route('conversations.sync', ['full_sync' => 1, 'page' => 1]))
            ->assertOk()
            ->assertJsonCount(20, 'conversations')
            ->assertJsonPath('has_more', true)
            ->assertJsonPath('page', 1);
        $this->getJson(route('conversations.sync', ['full_sync' => 1, 'page' => 3]))
            ->assertOk()
            ->assertJsonCount(6, 'conversations')
            ->assertJsonPath('has_more', false)
            ->assertJsonPath('page', 3);
    }

    public function test_quote_can_navigate_to_an_original_message_outside_the_loaded_window(): void
    {
        [$conversation, $user] = $this->fixture('Cliente com histórico');
        $original = $this->message($conversation, 'Mensagem original antiga');
        foreach (range(1, 55) as $index) {
            $this->message($conversation, 'Mensagem intermediária '.$index);
        }
        $reply = $this->message($conversation, 'Resposta atual');
        $reply->forceFill([
            'reply_to_message_id' => $original->id,
            'reply_to_external_message_id' => $original->external_message_id,
            'payload' => ['reply_context' => ['message_id' => $original->id, 'body' => $original->body]],
        ])->saveQuietly();

        $this->actingAs($user)->get(route('conversations.show', $conversation))
            ->assertOk()
            ->assertViewHas('visibleMessages', fn ($messages) => ! $messages->contains('id', $original->id))
            ->assertSee('data-scroll-to-message="'.$original->id.'"', false)
            ->assertSee("destination.searchParams.set('message_id'", false);

        $this->get(route('conversations.show', [$conversation, 'message_id' => $original->id]))
            ->assertOk()
            ->assertSee('Mensagem original antiga');
    }

    public function test_next_page_keeps_its_boundary_when_a_new_conversation_arrives(): void
    {
        [$conversation, $user] = $this->fixture('Primeira conversa');
        foreach (range(1, 25) as $index) {
            $copy = $conversation->replicate();
            $copy->last_message = 'Conversa '.$index;
            $copy->last_message_at = now()->subSeconds($index);
            $copy->saveQuietly();
        }

        $first = $this->actingAs($user)->getJson(route('conversations.sync', ['full_sync' => 1, 'page' => 1]))
            ->assertOk()->assertJsonCount(20, 'conversations')->json();
        $this->assertArrayHasKey('next_before_id', $first);

        $newest = $conversation->replicate();
        $newest->last_message_at = now()->addMinute();
        $newest->saveQuietly();

        $second = $this->getJson(route('conversations.sync', [
            'full_sync' => 1,
            'page' => 2,
            'before_id' => $first['next_before_id'],
            'before_at' => $first['next_before_at'],
        ]))->assertOk()->assertJsonCount(6, 'conversations')->json();

        $ids = array_merge(array_column($first['conversations'], 'id'), array_column($second['conversations'], 'id'));
        $this->assertCount(26, array_unique($ids));
        $this->assertNotContains($newest->id, $ids);
        $this->assertFalse($second['has_more']);
    }

    /** @return array{0:Conversation,1:User} */
    private function fixture(string $contactName, ?Organization $organization = null, ?Department $department = null): array
    {
        $organization ??= Organization::query()->create([
            'name' => 'Organização '.$contactName,
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);
        $department ??= Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Atendimento',
            'slug' => 'atendimento-'.$organization->id,
            'is_default' => true,
            'is_active' => true,
        ]);
        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => $contactName,
            'phone' => '5511'.str_pad((string) Contact::query()->count(), 9, '0', STR_PAD_LEFT),
            'is_active' => true,
        ]);
        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Canal '.$contact->id,
            'provider' => 'evolution_go',
            'instance_key' => 'channel-'.$contact->id,
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret',
            'status' => 'connected',
            'is_active' => true,
        ]);
        $conversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'open',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'last_message' => 'Última mensagem',
            'last_message_at' => now(),
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        return [$conversation->load('currentDepartment'), $user];
    }

    private function message(Conversation $conversation, string $body): ConversationMessage
    {
        $message = new ConversationMessage([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'external_message_id' => 'message-'.ConversationMessage::query()->count(),
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => $body,
            'status' => 'received',
            'received_at' => now(),
        ]);
        $message->saveQuietly();

        return $message;
    }
}
