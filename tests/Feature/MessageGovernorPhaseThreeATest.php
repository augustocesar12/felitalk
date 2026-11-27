<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\DomainEvent;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Messaging\ConversationAutomationState;
use App\Services\Messaging\ConversationAutomationStateResolver;
use App\Services\WhatsApp\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\GovernorScopeFixture;
use Tests\TestCase;

class MessageGovernorPhaseThreeATest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['event_engine.enabled' => true]);
        Queue::fake();
    }

    public function test_assignment_fields_without_human_evidence_do_not_suspend_automation(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $conversation->forceFill([
            'assigned_user_id' => $user->id,
            'assigned_at' => now(),
            'status' => 'open',
        ])->save();

        $this->assertSame(
            ConversationAutomationState::AutomationActive,
            app(ConversationAutomationStateResolver::class)->resolve($conversation->fresh()),
        );
    }

    public function test_manual_assignment_enters_human_active_and_records_domain_event(): void
    {
        [$organization, $conversation, $user] = $this->fixture();

        $this->actingAs($user)
            ->post("/conversations/{$conversation->id}/assign")
            ->assertRedirect("/conversations/{$conversation->id}");

        $this->assertSame(
            ConversationAutomationState::HumanActive,
            app(ConversationAutomationStateResolver::class)->resolve($conversation->fresh()),
        );

        $event = DomainEvent::query()
            ->where('organization_id', $organization->id)
            ->where('conversation_id', $conversation->id)
            ->where('type', 'conversation.human_taken_over')
            ->sole();

        $this->assertSame($user->id, $event->payload['assigned_user_id']);
        $this->assertSame('manual_assignment', $event->payload['reason']);
        $this->assertNotEmpty($event->payload['occurred_at']);
        $this->assertNotEmpty($event->payload['conversation_event_id']);
    }

    public function test_first_human_reply_records_takeover_without_using_legacy_bot_flags(): void
    {
        [$organization, $conversation, $user] = $this->fixture();

        $this->actingAs($user)
            ->postJson("/conversations/{$conversation->id}/messages", ['body' => 'Vou assumir.'])
            ->assertOk();

        $conversation->refresh();
        $this->assertSame($user->id, $conversation->assigned_user_id);
        $this->assertSame(ConversationAutomationState::HumanActive, app(ConversationAutomationStateResolver::class)->resolve($conversation));
        $this->assertDatabaseHas('domain_events', [
            'organization_id' => $organization->id,
            'conversation_id' => $conversation->id,
            'type' => 'conversation.human_taken_over',
        ]);
        $this->assertSame(
            'first_human_reply',
            DomainEvent::query()->where('type', 'conversation.human_taken_over')->sole()->payload['reason'],
        );
    }

    public function test_human_to_human_transfer_remains_human_active(): void
    {
        [$organization, $conversation, $firstUser, $department] = $this->fixture();
        $secondUser = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);
        $department->users()->attach($secondUser->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);

        $this->actingAs($firstUser)->post("/conversations/{$conversation->id}/assign");
        $this->actingAs($firstUser)
            ->post("/conversations/{$conversation->id}/transfer-user", [
                'assigned_user_id' => $secondUser->id,
                'reason' => 'Especialista necessario',
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        $this->assertSame($secondUser->id, $conversation->fresh()->assigned_user_id);
        $this->assertSame(
            ConversationAutomationState::HumanActive,
            app(ConversationAutomationStateResolver::class)->resolve($conversation->fresh()),
        );
        $this->assertSame(
            'agent_transfer',
            DomainEvent::query()->where('type', 'conversation.human_taken_over')->latest('id')->firstOrFail()->payload['reason'],
        );
    }

    public function test_department_transfer_is_human_pending_and_closed_is_distinct(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $conversation->forceFill([
            'assigned_user_id' => null,
            'assigned_at' => null,
            'status' => 'waiting',
        ])->save();
        $conversation->events()->create([
            'organization_id' => $organization->id,
            'department_id' => $conversation->current_department_id,
            'user_id' => $user->id,
            'event_type' => 'conversation.transferred_department',
            'description' => 'Transferencia para outra fila.',
            'from_user_id' => $user->id,
        ]);

        $resolver = app(ConversationAutomationStateResolver::class);
        $this->assertSame(ConversationAutomationState::HumanPending, $resolver->resolve($conversation->fresh()));

        $conversation->forceFill(['status' => 'closed', 'closed_at' => now()])->save();
        $this->assertSame(ConversationAutomationState::Closed, $resolver->resolve($conversation->fresh()));
    }

    public function test_reopen_state_follows_current_assignment_and_evidence(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $conversation->forceFill([
            'assigned_user_id' => $user->id,
            'assigned_at' => now(),
            'status' => 'open',
        ])->save();
        $conversation->events()->create([
            'organization_id' => $organization->id,
            'department_id' => $conversation->current_department_id,
            'user_id' => $user->id,
            'event_type' => 'conversation.assigned',
            'description' => 'Atribuida.',
            'to_user_id' => $user->id,
        ]);

        $resolver = app(ConversationAutomationStateResolver::class);
        $this->assertSame(ConversationAutomationState::HumanActive, $resolver->resolve($conversation->fresh()));

        $conversation->forceFill([
            'assigned_user_id' => null,
            'assigned_at' => null,
            'status' => 'waiting',
            'closed_at' => null,
        ])->save();
        $conversation->events()->create([
            'organization_id' => $organization->id,
            'department_id' => $conversation->current_department_id,
            'event_type' => 'conversation.reopened',
            'description' => 'Reaberta pela entrada do cliente.',
        ]);

        $this->assertSame(ConversationAutomationState::AutomationActive, $resolver->resolve($conversation->fresh()));
    }

    public function test_real_reopen_after_takeover_records_automation_resumed(): void
    {
        [$organization, $conversation, $user, $department, $instance] = $this->fixture();
        $this->actingAs($user)->post("/conversations/{$conversation->id}/assign");
        $conversation->forceFill([
            'status' => 'closed',
            'closed_at' => now(),
            'closed_by' => $user->id,
            'requires_human' => true,
            'bot_enabled' => false,
            'metadata' => array_merge($conversation->metadata ?? [], [
                'guided_scheduling' => [
                    'stage' => 'confirm',
                    'handoff' => true,
                    'version' => 4,
                    'generation' => 2,
                    'last_message_id' => 91,
                    'appointment_id' => 44,
                ],
            ]),
        ])->save();

        $reopened = app(ConversationService::class)->findOrCreateForIncomingMessage(
            $conversation->contact,
            $instance,
            ['body' => 'Quero reabrir', 'received_at' => now()],
        );

        $this->assertSame($conversation->id, $reopened->id);
        $this->assertSame(ConversationAutomationState::AutomationActive, app(ConversationAutomationStateResolver::class)->resolve($reopened));
        $this->assertFalse((bool) $reopened->requires_human);
        $this->assertTrue((bool) $reopened->bot_enabled);
        $this->assertNull($reopened->assigned_user_id);
        $this->assertSame('idle', data_get($reopened->metadata, 'guided_scheduling.stage'));
        $this->assertFalse((bool) data_get($reopened->metadata, 'guided_scheduling.handoff'));
        $this->assertSame(5, data_get($reopened->metadata, 'guided_scheduling.version'));
        $this->assertSame(3, data_get($reopened->metadata, 'guided_scheduling.generation'));
        $this->assertSame(91, data_get($reopened->metadata, 'guided_scheduling.last_message_id'));
        $this->assertSame(44, data_get($reopened->metadata, 'guided_scheduling.appointment_id'));
        $event = DomainEvent::query()->where('type', 'conversation.automation_resumed')->sole();
        $this->assertSame('inbound_reopen', $event->payload['reason']);
        $this->assertNotEmpty($event->payload['conversation_event_id']);
    }

    private function fixture(): array
    {
        $organization = Organization::create([
            'name' => 'Empresa',
            'is_active' => true,
            'plan' => 'pro',
            'settings' => ['automation_engine' => 'external'],
        ]);
        $department = Department::create([
            'organization_id' => $organization->id,
            'name' => 'Atendimento',
            'slug' => 'main-'.$organization->id,
            'is_default' => true,
            'is_active' => true,
        ]);
        $instance = WhatsappInstance::create([
            'organization_id' => $organization->id,
            'name' => 'Principal',
            'provider' => 'evolution_go',
            'instance_key' => 'test-'.$organization->id,
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret',
            'status' => 'connected',
            'is_active' => true,
        ]);
        GovernorScopeFixture::enableAll($organization, $instance);
        $contact = Contact::create([
            'organization_id' => $organization->id,
            'name' => 'Cliente',
            'phone' => '5511999990001',
            'is_active' => true,
        ]);
        $conversation = Conversation::create([
            'organization_id' => $organization->id,
            'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id,
            'current_department_id' => $department->id,
            'origin' => 'whatsapp',
            'status' => 'waiting',
            'opened_at' => now(),
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        return [$organization, $conversation, $user, $department, $instance];
    }
}
