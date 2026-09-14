<?php

namespace App\Observers;

use App\Events\ConversationChanged;
use App\Models\ConversationMessage;
use App\Services\Sla\SlaService;
use App\Tenancy\TenantContext;

class ConversationMessageObserver
{
    public bool $afterCommit = true;

    public function created(ConversationMessage $message): void
    {
        app(TenantContext::class)->run((int) $message->organization_id,
            fn () => app(SlaService::class)->registerFirstResponse($message));
        $this->broadcast($message, 'message.created');
    }

    public function updated(ConversationMessage $message): void
    {
        $this->broadcast($message, 'message.updated');
    }

    public function deleted(ConversationMessage $message): void
    {
        $this->broadcast($message, 'message.deleted');
    }

    private function broadcast(ConversationMessage $message, string $change): void
    {
        ConversationChanged::dispatch(
            (int) $message->organization_id,
            (int) $message->conversation_id,
            (int) $message->id,
            $change,
        );
    }
}
