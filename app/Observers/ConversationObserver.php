<?php

namespace App\Observers;

use App\Domain\Conversations\LegacyConversationStatusMapper;
use App\Models\Conversation;
use App\Services\Realtime\ConversationChangeRecorder;
use App\Services\Sla\SlaService;
use App\Tenancy\TenantContext;

class ConversationObserver
{
    public bool $afterCommit = true;

    public function created(Conversation $conversation): void
    {
        app(TenantContext::class)->run((int) $conversation->organization_id, function () use ($conversation): void {
            if ($conversation->canonical_status === null) {
                $conversation->forceFill([
                    'canonical_status' => app(LegacyConversationStatusMapper::class)->toCanonical($conversation->status)->value,
                ])->saveQuietly();
            }

            app(SlaService::class)->initialize($conversation->fresh());
        });
    }

    public function updated(Conversation $conversation): void
    {
        if ($conversation->wasChanged('status') && ! $conversation->wasChanged('canonical_status')) {
            $conversation->forceFill([
                'canonical_status' => app(LegacyConversationStatusMapper::class)->toCanonical($conversation->status)->value,
            ])->saveQuietly();
        }

        app(ConversationChangeRecorder::class)->recordConversation($conversation);
    }

    public function deleted(Conversation $conversation): void
    {
        app(ConversationChangeRecorder::class)->recordConversation($conversation, 'conversation.deleted');
    }
}
