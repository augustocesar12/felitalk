<?php

namespace App\Services\Assignments;

use App\Models\Conversation;
use App\Models\Department;
use App\Models\User;
use DomainException;

final class AssignmentPolicy
{
    public function assertAgentEligible(Conversation $conversation, User $agent, ?Department $department = null): void
    {
        if ((int) $conversation->organization_id !== (int) $agent->organization_id || ! $agent->is_active) {
            throw new DomainException('The agent is not eligible for this tenant.');
        }

        $departmentId = $department?->id ?? $conversation->current_department_id;

        if ($departmentId && ! $agent->departments()->whereKey($departmentId)->wherePivot('is_active', true)->exists()) {
            throw new DomainException('The agent is not active in the conversation department.');
        }
    }
}
