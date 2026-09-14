<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class ConversationPermissionService
{
    public function __construct(
        private readonly DepartmentHierarchyService $departmentHierarchyService,
    ) {}

    public function applyVisibility(Builder $query, User $user): Builder
    {
        $query->where('organization_id', $user->organization_id);

        if ($user->hasGlobalManagementAccess()) {
            return $query;
        }

        $departmentIds = $this->departmentHierarchyService
            ->visibleDepartmentIdsForUser($user, $user->organization_id);

        return $query->where(function (Builder $visibility) use ($user, $departmentIds): void {
            $visibility->where('assigned_user_id', $user->id)
                ->orWhere('requester_user_id', $user->id)
                ->orWhereIn('current_department_id', $departmentIds);
        });
    }

    public function canView(?User $user, Conversation $conversation): bool
    {
        if (! $user) {
            return true;
        }

        if ($user->organization_id !== $conversation->organization_id) {
            return false;
        }

        if ($conversation->origin === 'internal_portal' && $conversation->requester_user_id === $user->id) {
            return true;
        }

        return $this->departmentHierarchyService->conversationVisibleToUser($user, $conversation);
    }

    public function canReply(?User $user, Conversation $conversation): bool
    {
        if (request()->attributes->has('platform_view')) {
            return false;
        }
        if ($conversation->status === 'closed') {
            return false;
        }

        if (! $user) {
            return true;
        }

        if (! $this->canView($user, $conversation)) {
            return false;
        }

        if ($user->isViewer()) {
            return false;
        }

        if ($conversation->origin === 'internal_portal' && $conversation->requester_user_id === $user->id) {
            return true;
        }

        if ($user->hasGlobalManagementAccess()) {
            return true;
        }

        if ($conversation->assigned_user_id === null) {
            return $user->departments()
                ->where('departments.id', $conversation->current_department_id)
                ->wherePivot('is_active', true)
                ->exists();
        }

        if ($conversation->assigned_user_id === $user->id) {
            return true;
        }

        return $user->departments()
            ->where('departments.id', $conversation->current_department_id)
            ->wherePivot('is_active', true)
            ->wherePivotIn('role', ['responsible', 'manager'])
            ->exists();
    }

    public function canEditContact(?User $user, Conversation $conversation): bool
    {
        if (request()->attributes->has('platform_view')) {
            return false;
        }
        if (! $user) {
            return true;
        }

        if (! $this->canView($user, $conversation)) {
            return false;
        }

        if ($user->isViewer()) {
            return false;
        }

        return true;
    }

    public function canManageMessage(?User $user, Conversation $conversation, ConversationMessage $message): bool
    {
        if (! $user || ! $this->canReply($user, $conversation)) {
            return false;
        }

        if (
            $message->conversation_id !== $conversation->id
            || $message->organization_id !== $conversation->organization_id
        ) {
            return false;
        }

        if ($message->sender_user_id === $user->id) {
            return true;
        }

        return $user->hasGlobalManagementAccess()
            || $user->departments()
                ->where('departments.id', $conversation->current_department_id)
                ->wherePivot('is_active', true)
                ->wherePivotIn('role', ['responsible', 'manager'])
                ->exists();
    }

    public function canAssign(?User $user, Conversation $conversation): bool
    {
        if ($conversation->status === 'closed' || $conversation->assigned_user_id) {
            return false;
        }

        if (! $user) {
            return true;
        }

        return $this->canReply($user, $conversation);
    }

    public function canTransfer(?User $user, Conversation $conversation): bool
    {
        if (request()->attributes->has('platform_view')) {
            return false;
        }
        if (! $user) {
            return true;
        }

        if (! $this->canView($user, $conversation)) {
            return false;
        }

        if ($user->isViewer()) {
            return false;
        }

        if ($user->hasGlobalManagementAccess()) {
            return true;
        }

        $isDepartmentResponsible = $user->departments()
            ->where('departments.id', $conversation->current_department_id)
            ->wherePivot('is_active', true)
            ->wherePivotIn('role', ['responsible', 'manager'])
            ->exists();

        if ($isDepartmentResponsible) {
            return true;
        }

        if ($conversation->assigned_user_id === $user->id) {
            return $this->canReply($user, $conversation);
        }

        return $conversation->assigned_user_id === null
            && $user->departments()
                ->where('departments.id', $conversation->current_department_id)
                ->wherePivot('is_active', true)
                ->exists();
    }

    public function canClose(?User $user, Conversation $conversation): bool
    {
        if ($conversation->status === 'closed') {
            return false;
        }

        return $this->canTransfer($user, $conversation) || $this->canReply($user, $conversation);
    }

    public function canDelete(?User $user, Conversation $conversation): bool
    {
        if (request()->attributes->has('platform_view') || ! $user) {
            return false;
        }

        if (! $this->canView($user, $conversation) || $user->isViewer()) {
            return false;
        }

        if ($user->hasGlobalManagementAccess()) {
            return true;
        }

        return $user->departments()
            ->where('departments.id', $conversation->current_department_id)
            ->wherePivot('is_active', true)
            ->wherePivotIn('role', ['responsible', 'manager'])
            ->exists();
    }

    public function canReopen(?User $user, Conversation $conversation): bool
    {
        if (request()->attributes->has('platform_view')) {
            return false;
        }
        if ($conversation->status !== 'closed') {
            return false;
        }

        if (! $user) {
            return true;
        }

        if (! $this->canView($user, $conversation)) {
            return false;
        }

        if ($user->isViewer()) {
            return false;
        }

        return $user->hasGlobalManagementAccess()
            || ($conversation->origin === 'internal_portal' && $conversation->requester_user_id === $user->id)
            || $user->departments()
                ->where('departments.id', $conversation->current_department_id)
                ->wherePivot('is_active', true)
                ->wherePivotIn('role', ['responsible', 'manager'])
                ->exists();
    }
}
