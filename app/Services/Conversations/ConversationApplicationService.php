<?php

namespace App\Services\Conversations;

use App\Domain\Conversations\ConversationStatus;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\User;
use App\Services\Assignments\AssignmentService;
use App\Services\Audit\AuditTrailService;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;

final readonly class ConversationApplicationService
{
    public function __construct(
        private TenantContext $tenantContext,
        private AssignmentService $assignments,
        private ConversationLifecycleService $lifecycle,
    ) {}

    public function list(array $filters = []): Builder
    {
        $query = Conversation::query()->where('organization_id', $this->tenantContext->id());

        return $query
            ->when($filters['status'] ?? null, fn (Builder $builder, string $status) => $builder->where('canonical_status', $status))
            ->when($filters['department_id'] ?? null, fn (Builder $builder, int $departmentId) => $builder->where('current_department_id', $departmentId))
            ->when($filters['agent_id'] ?? null, fn (Builder $builder, int $agentId) => $builder->where('assigned_user_id', $agentId));
    }

    public function view(int $conversationId): Conversation
    {
        return Conversation::query()
            ->where('organization_id', $this->tenantContext->id())
            ->with(['contact.identities', 'currentDepartment', 'assignedUser', 'contexts', 'topics'])
            ->findOrFail($conversationId);
    }

    public function assign(Conversation $conversation, User $agent, User $actor, string $reason = 'manual'): Conversation
    {
        return $this->assignments->assign($conversation, $agent, $actor, 'manual', $reason);
    }

    public function transfer(Conversation $conversation, Department $department, User $actor, ?string $reason = null): Conversation
    {
        return $this->assignments->transferDepartment($conversation, $department, $actor, $reason);
    }

    public function changeStatus(Conversation $conversation, ConversationStatus $status, User $actor): Conversation
    {
        return $this->lifecycle->transition($conversation, $status, $actor);
    }

    public function close(Conversation $conversation, User $actor): Conversation
    {
        if ($conversation->canonicalStatus() !== ConversationStatus::Resolved) {
            $conversation = $this->lifecycle->transition($conversation, ConversationStatus::Resolved, $actor);
        }

        return $this->lifecycle->transition($conversation, ConversationStatus::Closed, $actor);
    }

    /**
     * Administrative reopen is the single documented exception to the canonical graph.
     * It is intentionally explicit here instead of weakening the domain state machine.
     */
    public function reopen(Conversation $conversation, User $actor): Conversation
    {
        if ($conversation->canonicalStatus() !== ConversationStatus::Closed) {
            return $this->lifecycle->transition($conversation, ConversationStatus::InService, $actor);
        }

        $before = $conversation->only(['status', 'canonical_status', 'closed_by', 'closed_at']);
        $conversation->forceFill([
            'status' => 'open',
            'canonical_status' => ConversationStatus::InService->value,
            'closed_by' => null,
            'closed_at' => null,
        ])->save();

        app(AuditTrailService::class)->record(
            'conversation.reopened_by_operator',
            $conversation,
            $before,
            $conversation->only(['status', 'canonical_status', 'closed_by', 'closed_at']),
            $actor,
        );

        return $conversation;
    }
}
