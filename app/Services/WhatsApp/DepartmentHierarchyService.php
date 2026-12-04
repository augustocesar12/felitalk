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

        if ($user->hasGlobalManagementAccess()) {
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
    public function visibleMessagesForConversation(Conversation $conversation, ?User $user, int $limit = 50): Collection
    {
        $query = $this->visibleMessagesQuery($conversation, $user);

        if (! $query) {
            return collect();
        }

        return $query->orderByDesc('id')->limit($limit)->get()->sortBy('id')->values();
    }

    /**
     * @return Collection<int, ConversationMessage>
     */
    public function visibleMessagesBeforeId(Conversation $conversation, ?User $user, int $beforeId, int $limit = 50): Collection
    {
        $query = $this->visibleMessagesQuery($conversation, $user);

        if (! $query) {
            return collect();
        }

        return $query
            ->where('id', '<', $beforeId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->sortBy('id')
            ->values();
    }

    /**
     * @return Collection<int, ConversationMessage>
     */
    public function visibleMessagesAfterId(Conversation $conversation, ?User $user, int $afterId): Collection
    {
        $query = $this->visibleMessagesQuery($conversation, $user);

        if (! $query) {
            return collect();
        }

        return $query
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit(101)
            ->get();
    }

    /**
     * @param  array<int>  $messageIds
     * @return Collection<int, ConversationMessage>
     */
    public function visibleMessagesByIds(Conversation $conversation, ?User $user, array $messageIds): Collection
    {
        $messageIds = array_values(array_unique(array_filter(array_map('intval', $messageIds))));

        if ($messageIds === []) {
            return collect();
        }

        $query = $this->visibleMessagesQuery($conversation, $user);

        if (! $query) {
            return collect();
        }

        return $query
            ->whereIn('id', $messageIds)
            ->orderBy('id')
            ->get();
    }

    /**
     * Opt-in for the selected external conversation only. Never grant access
     * to the conversation itself, other tenants, or embedded/platform views.
     */
    public function canViewFullCurrentHistory(Conversation $conversation, ?User $user): bool
    {
        return $user !== null
            && $user->organization_id === $conversation->organization_id
            && ! $user->isViewer()
            && $conversation->origin === 'whatsapp'
            && $conversation->contact_id !== null
            && ! request()->attributes->has('embed_grant')
            && ! request()->attributes->has('platform_view')
            && data_get($conversation->organization?->settings, 'share_current_conversation_history') === true
            && $this->conversationVisibleToUser($user, $conversation);
    }

    private function visibleMessagesQuery(Conversation $conversation, ?User $user): ?Builder
    {
        $canViewInternalOwnConversation = $conversation->isInternalPortal()
            && $user
            && $conversation->requester_user_id === $user->id;
        $visibleDepartmentIds = $this->visibleDepartmentIdsForUser($user, $conversation->organization_id);

        if (! $conversation->isInternalPortal() && ! $conversation->contact_id) {
            return null;
        }

        $relatedConversationIds = $conversation->isInternalPortal()
            ? [$conversation->id]
            : $this->relatedExternalConversationIds($conversation);

        if ($relatedConversationIds === []) {
            return null;
        }

        $shareCurrentHistory = $this->canViewFullCurrentHistory($conversation, $user);

        return ConversationMessage::query()
            ->with([
                'senderUser',
                'department',
                'attachments.transcription',
                'replyToMessage.senderUser',
                'replyToMessage.conversation.contact',
                'replyToMessage.attachments',
            ])
            ->where('organization_id', $conversation->organization_id)
            ->whereIn('conversation_id', $relatedConversationIds)
            ->when(
                $canViewInternalOwnConversation,
                fn (Builder $query) => $query,
                fn (Builder $query) => $query->where(function (Builder $visibility) use ($visibleDepartmentIds, $shareCurrentHistory, $conversation): void {
                    $visibility->whereIn('department_id', $visibleDepartmentIds);
                    if ($shareCurrentHistory) {
                        $visibility->orWhere('conversation_id', $conversation->id);
                    }
                })
            );
    }

    /**
     * @return array<int>
     */
    private function relatedExternalConversationIds(Conversation $conversation): array
    {
        $conversation->loadMissing('whatsappInstance');

        return Conversation::query()
            ->with('whatsappInstance')
            ->where('organization_id', $conversation->organization_id)
            ->where('contact_id', $conversation->contact_id)
            ->orderBy('id')
            ->get()
            ->filter(fn (Conversation $candidate) => $candidate->sharesChannelWith($conversation))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
