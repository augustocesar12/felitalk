<?php

use App\Models\Conversation;
use App\Models\User;
use App\Services\WhatsApp\ConversationPermissionService;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('organizations.{organizationId}.conversations.{conversationId}', function (
    User $user,
    int $organizationId,
    int $conversationId
): bool {
    $conversation = Conversation::query()
        ->where('organization_id', $organizationId)
        ->find($conversationId);

    if (! $conversation) {
        return false;
    }

    return $user->isSuperAdmin()
        || app(ConversationPermissionService::class)->canView($user, $conversation);
});

Broadcast::channel('organizations.{organizationId}.conversations', function (
    User $user,
    int $organizationId
): bool {
    return $user->isSuperAdmin() || (int) $user->organization_id === $organizationId;
});
