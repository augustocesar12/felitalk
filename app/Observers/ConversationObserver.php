<?php

namespace App\Observers;

use App\Domain\Conversations\LegacyConversationStatusMapper;
use App\Events\ConversationChanged;
use App\Models\Conversation;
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

        ConversationChanged::dispatch(
            (int) $conversation->organization_id,
            (int) $conversation->id,
            null,
            'conversation.updated',
        );
    }
}
