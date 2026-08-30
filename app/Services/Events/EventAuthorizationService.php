<?php

namespace App\Services\Events;

use App\Models\Conversation;
use App\Models\Department;
use App\Models\Event;
use App\Models\User;

class EventAuthorizationService
{
    public function departmentCanSell(Department $department, Event $event, bool $requireOpenSales = true): bool
    {
        return $department->event_table_sales_enabled
            && $event->authorizesDepartment($department)
            && (! $requireOpenSales || $event->salesAreOpen());
    }

    public function userCanOperate(?User $user, Conversation $conversation, Event $event): bool
    {
        $department = $conversation->currentDepartment;

        return $user !== null
            && $department !== null
            && $user->organization_id === $event->organization_id
            && $user->canSellEventTables($department->id)
            && $this->departmentCanSell($department, $event);
    }

    public function userCanManage(?User $user, Event $event): bool
    {
        if (! $user || $user->organization_id !== $event->organization_id) {
            return false;
        }
        if ($user->hasGlobalManagementAccess()) {
            return true;
        }

        return $event->available_to_all_enabled_departments
            ? $user->canManageEventSales()
            : $event->departments()->whereIn('departments.id', $user->managedDepartmentIds($event->organization_id))->exists();
    }
}
