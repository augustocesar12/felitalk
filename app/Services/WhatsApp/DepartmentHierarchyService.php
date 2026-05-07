<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class DepartmentHierarchyService
{
    /**
     * @return Collection<int, Department>
     */
    public function departmentsForOrganization(int $organizationId): Collection
    {
        return Department::query()
            ->where('organization_id', $organizationId)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * @return array<int>
     */
    public function descendantDepartmentIds(int $organizationId, int $departmentId): array
    {
        $departments = $this->departmentsForOrganization($organizationId);
        $childrenMap = $departments
            ->groupBy('parent_department_id')
            ->map(fn (Collection $items) => $items->pluck('id')->all());

        $ids = [];
        $stack = [$departmentId];

        while ($stack !== []) {
            $currentId = array_pop($stack);
            $children = $childrenMap->get($currentId, []);

            foreach ($children as $childId) {
                if (in_array($childId, $ids, true)) {
                    continue;
                }

                $ids[] = $childId;
                $stack[] = $childId;
            }
        }

        return $ids;
    }

    /**
     * @return array<int>
     */
    public function visibleDepartmentIdsForUser(?User $user, int $organizationId): array
    {
        if (! $user) {
            return Department::query()
                ->where('organization_id', $organizationId)
                ->pluck('id')
                ->all();
        }

        if ($user->organization_id !== $organizationId) {
            return [];
        }

        if ($user->isAdmin() || $user->isManager()) {
            return Department::query()
                ->where('organization_id', $organizationId)
                ->pluck('id')
                ->all();
        }

        $memberships = $user->departments()
            ->where('departments.organization_id', $organizationId)
            ->wherePivot('is_active', true)
            ->get();

        $visibleIds = [];

        foreach ($memberships as $department) {
            $visibleIds[] = $department->id;

            if (
                (bool) ($department->pivot->can_view_descendant_histories ?? false)
                || in_array($department->pivot->role, ['responsible', 'manager'], true)
            ) {
                $visibleIds = array_merge(
                    $visibleIds,
                    $this->descendantDepartmentIds($organizationId, $department->id)
                );
            }
        }

        return array_values(array_unique($visibleIds));
    }

    public function conversationVisibleToUser(?User $user, Conversation $conversation): bool
    {
        if (! $user) {
            return true;
        }

        return in_array(
            $conversation->current_department_id,
            $this->visibleDepartmentIdsForUser($user, $conversation->organization_id),
            true
        ) || $conversation->assigned_user_id === $user->id;
    }

    /**
     * @return Collection<int, ConversationMessage>
     */
    public function visibleMessagesForConversation(Conversation $conversation, ?User $user): Collection
    {
        $conversation->loadMissing('contact');

        if (! $conversation->contact_id) {
            return collect();
        }

        $visibleDepartmentIds = $this->visibleDepartmentIdsForUser($user, $conversation->organization_id);

        return ConversationMessage::query()
            ->with(['senderUser', 'department', 'attachments'])
            ->where('organization_id', $conversation->organization_id)
            ->whereHas('conversation', function (Builder $query) use ($conversation) {
                $query->where('contact_id', $conversation->contact_id);
            })
            ->when(
                $visibleDepartmentIds !== [],
                fn (Builder $query) => $query->whereIn('department_id', $visibleDepartmentIds),
                fn (Builder $query) => $query->whereRaw('1 = 0')
            )
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, ConversationMessage>
     */
    public function visibleMessagesAfterId(Conversation $conversation, ?User $user, int $afterId): Collection
    {
        $conversation->loadMissing('contact');
        $visibleDepartmentIds = $this->visibleDepartmentIdsForUser($user, $conversation->organization_id);

        return ConversationMessage::query()
            ->with(['senderUser', 'department', 'attachments'])
            ->where('organization_id', $conversation->organization_id)
            ->where('id', '>', $afterId)
            ->whereHas('conversation', function (Builder $query) use ($conversation) {
                $query->where('contact_id', $conversation->contact_id);
            })
            ->when(
                $visibleDepartmentIds !== [],
                fn (Builder $query) => $query->whereIn('department_id', $visibleDepartmentIds),
                fn (Builder $query) => $query->whereRaw('1 = 0')
            )
            ->orderBy('id')
            ->get();
    }
}
