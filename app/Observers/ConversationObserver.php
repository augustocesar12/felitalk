<?php

namespace App\Observers;

use App\Events\ConversationChanged;
use App\Models\Conversation;

class ConversationObserver
{
    public bool $afterCommit = true;

    public function updated(Conversation $conversation): void
    {
        ConversationChanged::dispatch(
            (int) $conversation->organization_id,
            (int) $conversation->id,
            null,
            'conversation.updated',
        );
    }
}
