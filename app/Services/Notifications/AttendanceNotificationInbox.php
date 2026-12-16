<?php

namespace App\Services\Notifications;

use App\Models\Conversation;
use App\Models\User;
use App\Services\WhatsApp\DepartmentHierarchyService;
use Illuminate\Database\Eloquent\Builder;

final readonly class AttendanceNotificationInbox
{
    public function __construct(private DepartmentHierarchyService $hierarchy) {}

    public function forUser(User $user): array
    {
        if (! $user->is_active || $user->isViewer() || ! $user->hasFeature('conversations')
            || request()->attributes->has('platform_view') || ! $user->organization_id) {
            return ['unread_count' => 0, 'items' => []];
        }

        $organizationId = (int) $user->organization_id;
        $visibleDepartments = $this->hierarchy->visibleDepartmentIdsForUser($user, $organizationId);
        $query = Conversation::query()->where('organization_id', $organizationId)
            ->where('status', '!=', 'closed')->where('unread_count', '>', 0)
            ->where(function (Builder $visible) use ($user, $visibleDepartments) {
                $visible->where('assigned_user_id', $user->id)
                    ->orWhereIn('current_department_id', $visibleDepartments)
                    ->orWhere(function (Builder $internal) use ($user) {
                        $internal->where('origin', 'internal_portal')->where('requester_user_id', $user->id);
                    });
            });

        // Match reply authorization, not merely visibility of department history.
        if (! $user->hasGlobalManagementAccess()) {
            $memberships = $user->departments()->where('departments.organization_id', $organizationId)
                ->wherePivot('is_active', true)->get();
            $departmentIds = $memberships->pluck('id')->all();
            $responsibleIds = $memberships->filter(fn ($department) => in_array($department->pivot->role, ['responsible', 'manager'], true))->pluck('id')->all();
            $query->where(function (Builder $replyable) use ($user, $departmentIds, $responsibleIds) {
                $replyable->where('assigned_user_id', $user->id)
                    ->orWhere(function (Builder $internal) use ($user) {
                        $internal->where('origin', 'internal_portal')->where('requester_user_id', $user->id);
                    })
                    ->orWhere(function (Builder $unassigned) use ($departmentIds) {
                        $unassigned->whereNull('assigned_user_id')->whereIn('current_department_id', $departmentIds);
                    })
                    ->orWhereIn('current_department_id', $responsibleIds);
            });
        }

        $count = (int) (clone $query)->sum('unread_count');
        $items = $query->with(['contact' => fn ($contact) => $contact->where('organization_id', $organizationId)])
            ->orderByDesc('last_message_at')->orderByDesc('id')->limit(6)->get()
            ->map(fn (Conversation $conversation) => [
                'id' => 'attendance-inbox-'.$conversation->id,
                'title' => $conversation->contact?->name ?: 'Atendimento #'.$conversation->id,
                'message' => $conversation->unread_count.' mensagem'.($conversation->unread_count === 1 ? '' : 's').' não lida'.($conversation->unread_count === 1 ? '' : 's'),
                'url' => route('conversations.show', $conversation),
                'read_at' => null,
            ])->values()->all();

        return ['unread_count' => $count, 'items' => $items];
    }
}
