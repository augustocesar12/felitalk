<?php

namespace App\Services\Notifications;

use App\Mail\DepartmentInternalConversationMail;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\User;
use App\Services\Mail\InstanceMailService;
use Illuminate\Support\Str;

class DepartmentMailNotificationService
{
    public function __construct(
        private readonly InstanceMailService $mailService,
    ) {
    }

    public function notifyNewInternalConversation(Conversation $conversation, Department $department, ?User $actor = null): bool
    {
        if (! $conversation->isInternalPortal()) {
            return false;
        }

        $typeLabel = $conversation->internalRequestType() === 'ticket' ? 'chamado interno' : 'solicitacao interna';
        $summary = Str::limit((string) $conversation->last_message, 220);

        return $this->mailService->sendForDepartment(
            $department,
            new DepartmentInternalConversationMail(
                department: $department,
                conversation: $conversation,
                headline: 'Nova ' . $typeLabel . ' para ' . $department->name,
                summary: $summary,
                actor: $actor,
                reason: null,
                portalUrl: route('conversations.show', $conversation),
            )
        );
    }

    public function notifyTransferredInternalConversation(Conversation $conversation, Department $department, ?User $actor = null, ?string $reason = null): bool
    {
        if (! $conversation->isInternalPortal()) {
            return false;
        }

        $summary = Str::limit((string) $conversation->last_message, 220);

        return $this->mailService->sendForDepartment(
            $department,
            new DepartmentInternalConversationMail(
                department: $department,
                conversation: $conversation,
                headline: 'Solicitação interna encaminhada para ' . $department->name,
                summary: $summary,
                actor: $actor,
                reason: $reason,
                portalUrl: route('conversations.show', $conversation),
            )
        );
    }
}
