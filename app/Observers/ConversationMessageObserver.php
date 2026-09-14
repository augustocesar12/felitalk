<?php

namespace App\Observers;

use App\Models\ConversationMessage;
use App\Services\Realtime\ConversationChangeRecorder;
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
        app(ConversationChangeRecorder::class)->recordMessage($message, $change);
    }
}
