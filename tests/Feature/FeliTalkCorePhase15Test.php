<?php

namespace Tests\Feature;

use App\Domain\Conversations\ConversationStatus;
use App\Domain\Conversations\LegacyConversationStatusMapper;
use App\Models\AutomationRule;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Organization;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\SlaPolicy;
use App\Models\User;
use App\Services\Assignments\AssignmentService;
use App\Services\Automation\RuleExecutor;
use App\Services\Contacts\ContactIdentityService;
use App\Services\Conversations\ConversationContextService;
use App\Services\Conversations\ConversationLifecycleService;
use App\Services\Conversations\TimelineService;
use App\Services\Opportunities\OpportunityService;
use App\Services\Sla\SlaService;
use App\Tenancy\TenantContext;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FeliTalkCorePhase15Test extends TestCase
{
    use RefreshDatabase;

    public function test_contact_identity_supports_dual_write_and_tenant_isolation(): void
    {
        [$organization, $department, $user, $contact] = $this->coreFixture();
        $other = $this->organization('Other');

        app(TenantContext::class)->run($organization, function () use ($contact): void {
            $identity = app(ContactIdentityService::class)->upsert($contact, 'email', ' CLIENTE@EXAMPLE.COM ');
            $this->assertSame('cliente@example.com', $identity->normalized_value);
            $this->assertSame('cliente@example.com', $contact->fresh()->email);
        });

        $this->expectException(\LogicException::class);
        app(TenantContext::class)->run($other,
            fn () => app(ContactIdentityService::class)->upsert($contact, 'phone', '5511999999999'));
    }

    public function test_context_topic_and_canonical_state_are_generic(): void
    {
        [$organization, $department, $user, $contact, $conversation] = $this->coreFixture(withConversation: true);

        app(TenantContext::class)->run($organization, function () use ($conversation, $user): void {
            $context = app(ConversationContextService::class)->start($conversation, 'support');
            $topic = app(ConversationContextService::class)->addTopic($conversation, 'Contract renewal', context: $context);
            $this->assertSame('support', $context->type);
            $this->assertSame('Contract renewal', $topic->name);

            app(ConversationLifecycleService::class)->transition($conversation->fresh(), ConversationStatus::InService, $user);
            $this->assertSame('in_service', $conversation->fresh()->canonical_status);
            $this->assertSame('open', $conversation->fresh()->status);
        });
    }

    public function test_invalid_conversation_transition_is_rejected(): void
    {
        [$organization, $department, $user, $contact, $conversation] = $this->coreFixture(withConversation: true);

        app(TenantContext::class)->run($organization, function () use ($conversation, $user): void {
            $conversation->forceFill(['canonical_status' => 'closed', 'status' => 'closed'])->saveQuietly();
            $this->expectException(DomainException::class);
            app(ConversationLifecycleService::class)->transition($conversation, ConversationStatus::InService, $user);
        });
    }

    public function test_assignment_is_locked_tenant_aware_and_idempotent(): void
    {
        [$organization, $department, $user, $contact, $conversation] = $this->coreFixture(withConversation: true);
        $department->users()->attach($user->id, ['organization_id' => $organization->id, 'role' => 'member', 'is_active' => true]);

        app(TenantContext::class)->run($organization, function () use ($conversation, $user): void {
            app(AssignmentService::class)->assign($conversation, $user, $user);
            app(AssignmentService::class)->assign($conversation->fresh(), $user, $user);
        });

        $this->assertSame($user->id, $conversation->fresh()->assigned_user_id);
        $this->assertDatabaseCount('conversation_assignments', 1);
    }

    public function test_sla_policy_initializes_and_detects_breach(): void
    {
        [$organization, $department, $user, $contact, $conversation] = $this->coreFixture(withConversation: true);
        SlaPolicy::query()->create([
            'organization_id' => $organization->id, 'department_id' => $department->id,
            'priority' => 'normal', 'first_response_minutes' => 5, 'resolution_minutes' => 30,
        ]);

        app(TenantContext::class)->run($organization, function () use ($conversation): void {
            app(SlaService::class)->initialize($conversation);
            $conversation->forceFill(['first_response_due_at' => now()->subMinute()])->saveQuietly();
            $result = app(SlaService::class)->evaluate($conversation->fresh());
            $this->assertTrue($result['breached']);
        });

        $this->assertNotNull($conversation->fresh()->breached_at);
    }

    public function test_opportunity_and_rule_engine_execute_without_vertical_dependencies(): void
    {
        [$organization, $department, $user, $contact, $conversation] = $this->coreFixture(withConversation: true);
        $pipeline = Pipeline::query()->create(['organization_id' => $organization->id, 'name' => 'Sales']);
        $stage = PipelineStage::query()->create([
            'organization_id' => $organization->id, 'pipeline_id' => $pipeline->id,
            'name' => 'Qualified', 'key' => 'qualified', 'default_probability' => 40,
        ]);

        app(TenantContext::class)->run($organization, function () use ($conversation, $stage, $user, $organization): void {
            $opportunity = app(OpportunityService::class)->createFromConversation($conversation, $stage,
                ['title' => 'Generic contract'], $user);
            $this->assertSame($conversation->id, $opportunity->conversation_id);

            $rule = AutomationRule::query()->create([
                'organization_id' => $organization->id, 'name' => 'Urgent support', 'trigger' => 'message.received',
                'conditions' => [['field' => 'conversation.priority', 'operator' => 'equals', 'value' => 'normal']],
                'actions' => [['action' => 'set_priority', 'parameters' => ['priority' => 'urgent']]],
            ]);
            $facts = ['conversation' => ['priority' => 'normal']];
            $dryRun = app(RuleExecutor::class)->execute($rule, $conversation, $facts, dryRun: true);
            $this->assertTrue($dryRun['matched']);
            $this->assertSame('normal', $conversation->fresh()->priority);
            app(RuleExecutor::class)->execute($rule, $conversation, $facts, correlationId: 'test-correlation');
            $this->assertSame('urgent', $conversation->fresh()->priority);
        });
    }

    public function test_legacy_status_mapper_covers_all_known_values(): void
    {
        $mapper = app(LegacyConversationStatusMapper::class);

        foreach (['waiting', 'open', 'analysis', 'paused', 'resolved', 'canceled', 'closed',
            'pending_contact', 'pending_agent', 'transferred'] as $legacy) {
            $this->assertInstanceOf(ConversationStatus::class, $mapper->toCanonical($legacy));
        }
    }

    public function test_new_opportunity_endpoints_reject_cross_tenant_resources(): void
    {
        [$organization, $department, $user, $contact, $conversation] = $this->coreFixture(withConversation: true);
        $other = $this->organization('Other tenant');
        $otherUser = User::factory()->create(['organization_id' => $other->id, 'role' => User::ROLE_ADMIN]);
        $pipeline = Pipeline::query()->create(['organization_id' => $organization->id, 'name' => 'Tenant pipeline']);
        $stage = PipelineStage::query()->create([
            'organization_id' => $organization->id, 'pipeline_id' => $pipeline->id,
            'name' => 'Open', 'key' => 'open', 'default_probability' => 10,
        ]);

        $this->actingAs($otherUser)->post("/opportunities/conversations/{$conversation->id}", [
            'stage_id' => $stage->id, 'title' => 'Forbidden',
        ])->assertForbidden();
        $this->actingAs($otherUser)->put("/opportunities/settings/pipelines/{$pipeline->id}", [
            'name' => 'Hijacked',
        ])->assertForbidden();
    }

    public function test_opportunity_pages_render_with_the_application_layout(): void
    {
        [$organization, $department, $user] = $this->coreFixture();

        $this->actingAs($user)
            ->get('/opportunities')
            ->assertOk()
            ->assertSee('Oportunidades');

        $this->actingAs($user)
            ->get('/opportunities/settings/pipelines')
            ->assertOk()
            ->assertSee('Pipelines');
    }

    public function test_generic_timeline_projects_messages_assignments_and_opportunities(): void
    {
        [$organization, $department, $user, $contact, $conversation] = $this->coreFixture(withConversation: true);
        $department->users()->attach($user->id, ['organization_id' => $organization->id, 'role' => 'member', 'is_active' => true]);

        app(TenantContext::class)->run($organization, function () use ($conversation, $user): void {
            app(AssignmentService::class)->assign($conversation, $user, $user);
            $timeline = app(TimelineService::class)->forConversation($conversation->fresh());
            $this->assertTrue($timeline->contains(fn (array $entry) => $entry['type'] === 'assignment'));
        });
    }

    private function coreFixture(bool $withConversation = false): array
    {
        $organization = $this->organization('Core tenant');
        $department = Department::query()->create([
            'organization_id' => $organization->id, 'name' => 'Support', 'slug' => 'support', 'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]);
        $contact = Contact::query()->create([
            'organization_id' => $organization->id, 'name' => 'Generic contact', 'phone' => '5511988887777',
            'contact_type' => 'prospect', 'is_active' => true,
        ]);
        $fixture = [$organization, $department, $user, $contact];

        if ($withConversation) {
            $fixture[] = Conversation::query()->create([
                'organization_id' => $organization->id, 'contact_id' => $contact->id,
                'current_department_id' => $department->id, 'status' => 'waiting',
                'canonical_status' => 'waiting_agent', 'priority' => 'normal', 'origin' => 'whatsapp',
            ]);
        }

        return $fixture;
    }

    private function organization(string $name): Organization
    {
        return Organization::query()->create([
            'name' => $name, 'timezone' => 'America/Sao_Paulo', 'plan' => 'pro', 'is_active' => true,
        ]);
    }
}
