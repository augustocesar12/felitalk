<?php

namespace App\Services\Scheduling;

use App\Models\Conversation;
use App\Models\User;
use App\Services\Features\EntitlementService;
use App\Services\WhatsApp\ConversationPermissionService;

final readonly class SchedulingAccess
{
    public function __construct(
        private EntitlementService $entitlements,
        private ConversationPermissionService $conversations,
    ) {}

    public function enabled(User $user, Conversation $conversation): bool
    {
        return $this->enabledForOrganization($user)
            && $user->organization_id === $conversation->organization_id
            && $conversation->contact_id !== null
            && $conversation->origin !== 'internal_portal'
            && $this->conversations->canView($user, $conversation);
    }

    public function enabledForOrganization(User $user): bool
    {
        return $user->is_active
            && ! $user->isViewer()
            && $this->entitlements->allows($user->organization, 'scheduling.enabled');
    }
}
