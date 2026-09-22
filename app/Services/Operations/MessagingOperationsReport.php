<?php

namespace App\Services\Operations;

use App\Models\ConversationMessage;
use App\Models\DomainEvent;
use Illuminate\Database\Eloquent\Builder;

final class MessagingOperationsReport
{
    public function blockedEvents(): Builder
    {
        return DomainEvent::query()->where('status', 'pending')->whereExists(function ($query): void {
            $query->selectRaw('1')->from('domain_events as prior')
                ->whereColumn('prior.organization_id', 'domain_events.organization_id')
                ->whereRaw('(prior.conversation_id = domain_events.conversation_id OR (prior.conversation_id IS NULL AND domain_events.conversation_id IS NULL))')
                ->whereColumn('prior.id', '<', 'domain_events.id')
                ->where('prior.status', 'failed');
        });
    }

    public function uncertainMessages(): Builder
    {
        return ConversationMessage::query()->where('direction', 'outbound')
            ->where('payload->delivery_uncertain', true);
    }

    /** @return array<string, int> */
    public function counts(int $staleMinutes): array
    {
        $olderThan = now()->subMinutes(max(1, $staleMinutes));

        return [
            'failed_events' => DomainEvent::query()->where('status', 'failed')->count(),
            'blocked_events' => $this->blockedEvents()->count(),
            'uncertain_messages' => $this->uncertainMessages()->count(),
            'stale_sending' => ConversationMessage::query()->where('direction', 'outbound')->where('status', 'sending')->where('updated_at', '<', $olderThan)->count(),
            'stale_pending' => ConversationMessage::query()->where('direction', 'outbound')->where('status', 'pending')->where('created_at', '<', $olderThan)->count(),
            'failed_messages' => ConversationMessage::query()->where('direction', 'outbound')->where('status', 'failed')->count(),
        ];
    }
}
