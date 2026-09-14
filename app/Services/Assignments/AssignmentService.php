<?php

namespace App\Services\Assignments;

use App\Domain\Conversations\ConversationStateMachine;
use App\Domain\Conversations\ConversationStatus;
use App\Domain\Conversations\LegacyConversationStatusMapper;
use App\Models\Conversation;
use App\Models\ConversationAssignment;
use App\Models\Department;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Tenancy\TenantContext;
use DomainException;
use Illuminate\Support\Facades\DB;

final readonly class AssignmentService
{
    public function __construct(
        private TenantContext $tenantContext,
        private AssignmentPolicy $policy,
        private LegacyConversationStatusMapper $statusMapper,
        private ConversationStateMachine $stateMachine,
        private AuditTrailService $audit,
    ) {}

    public function assign(
        Conversation $conversation,
        User $agent,
        ?User $actor = null,
        string $strategy = 'manual',
        ?string $reason = null,
    ): Conversation {
        if (! in_array($strategy, ConversationAssignment::STRATEGIES, true)) {
            throw new DomainException('Unsupported assignment strategy.');
        }

        $this->tenantContext->assertOrganization((int) $conversation->organization_id);

        return DB::transaction(function () use ($conversation, $agent, $actor, $strategy, $reason): Conversation {
            $locked = Conversation::query()
                ->where('organization_id', $this->tenantContext->id())
                ->lockForUpdate()
                ->findOrFail($conversation->id);

            $this->policy->assertAgentEligible($locked, $agent);

            if ((int) $locked->assigned_user_id === (int) $agent->id
                && $locked->canonicalStatus() === ConversationStatus::InService) {
                return $locked;
            }

            $fromStatus = $locked->canonicalStatus();
            $this->stateMachine->assertCanTransition($fromStatus, ConversationStatus::InService);
            $before = $locked->only(['assigned_user_id', 'current_department_id', 'status', 'canonical_status']);

            $locked->forceFill([
                'assigned_user_id' => $agent->id,
                'assigned_at' => now(),
                'status' => $this->statusMapper->toLegacy(ConversationStatus::InService),
                'canonical_status' => ConversationStatus::InService->value,
            ])->save();

            $this->record($locked, $before['assigned_user_id'], $agent->id, $before['current_department_id'],
                $locked->current_department_id, $actor, $strategy, $reason);
            $this->audit->record('conversation.assigned', $locked, $before,
                $locked->only(['assigned_user_id', 'current_department_id', 'status', 'canonical_status']), $actor);

            return $locked;
        });
    }

    public function assignAutomatically(Conversation $conversation, string $strategy, ?User $actor = null): Conversation
    {
        $this->tenantContext->assertOrganization((int) $conversation->organization_id);
        $candidates = User::query()
            ->where('organization_id', $this->tenantContext->id())
            ->where('is_active', true)
            ->whereHas('departments', fn ($query) => $query
                ->whereKey($conversation->current_department_id)
                ->where('department_user.is_active', true));

        $agent = match ($strategy) {
            'round_robin' => $candidates->orderByRaw('(select max(id) from conversation_assignments where to_agent_id = users.id) asc')->orderBy('id')->first(),
            'least_loaded' => $candidates->withCount(['assignedConversations' => fn ($query) => $query
                ->whereNotIn('canonical_status', ['resolved', 'closed'])])->orderBy('assigned_conversations_count')->orderBy('id')->first(),
            default => throw new DomainException('Automatic assignment requires round_robin or least_loaded.'),
        };

        if (! $agent) {
            throw new DomainException('No eligible agent is available.');
        }

        return $this->assign($conversation, $agent, $actor, $strategy);
    }

    public function transferDepartment(
        Conversation $conversation,
        Department $department,
        ?User $actor = null,
        ?string $reason = null,
    ): Conversation {
        $this->tenantContext->assertOrganization((int) $conversation->organization_id);

        if ((int) $department->organization_id !== $this->tenantContext->id() || ! $department->is_active) {
            throw new DomainException('The target department is not eligible for this tenant.');
        }

        return DB::transaction(function () use ($conversation, $department, $actor, $reason): Conversation {
            $locked = Conversation::query()->where('organization_id', $this->tenantContext->id())
                ->lockForUpdate()->findOrFail($conversation->id);
            $before = $locked->only(['assigned_user_id', 'current_department_id', 'status', 'canonical_status']);
            $locked->forceFill([
                'current_department_id' => $department->id,
                'assigned_user_id' => null,
                'assigned_at' => null,
                'status' => $this->statusMapper->toLegacy(ConversationStatus::WaitingAgent),
                'canonical_status' => ConversationStatus::WaitingAgent->value,
            ])->save();

            $this->record($locked, $before['assigned_user_id'], null, $before['current_department_id'],
                $department->id, $actor, 'manual', $reason);
            $this->audit->record('conversation.transferred_department', $locked, $before,
                $locked->only(['assigned_user_id', 'current_department_id', 'status', 'canonical_status']), $actor);

            return $locked;
        });
    }

    private function record(
        Conversation $conversation,
        ?int $fromAgent,
        ?int $toAgent,
        ?int $fromDepartment,
        ?int $toDepartment,
        ?User $actor,
        string $strategy,
        ?string $reason,
    ): void {
        ConversationAssignment::query()->create([
            'organization_id' => $this->tenantContext->id(),
            'conversation_id' => $conversation->id,
            'from_agent_id' => $fromAgent,
            'to_agent_id' => $toAgent,
            'from_department_id' => $fromDepartment,
            'to_department_id' => $toDepartment,
            'actor_id' => $actor?->id,
            'strategy' => $strategy,
            'reason' => $reason,
            'assigned_at' => now(),
        ]);
    }
}
