<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\User;

class ConversationPermissionService
{
    public function __construct(
        private readonly DepartmentHierarchyService $departmentHierarchyService,
    ) {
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

        if (in_array($user->role, [User::ROLE_ADMIN, User::ROLE_MANAGER], true)) {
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
        if (! $user) {
            return true;
        }

        if (! $this->canView($user, $conversation)) {
            return false;
        }

        if ($user->isViewer()) {
            return false;
        }

        if (in_array($user->role, [User::ROLE_ADMIN, User::ROLE_MANAGER], true)) {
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

    public function canReopen(?User $user, Conversation $conversation): bool
    {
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

        return in_array($user->role, [User::ROLE_ADMIN, User::ROLE_MANAGER], true)
            || ($conversation->origin === 'internal_portal' && $conversation->requester_user_id === $user->id)
            || $user->departments()
                ->where('departments.id', $conversation->current_department_id)
                ->wherePivot('is_active', true)
                ->wherePivotIn('role', ['responsible', 'manager'])
                ->exists();
    }
}
