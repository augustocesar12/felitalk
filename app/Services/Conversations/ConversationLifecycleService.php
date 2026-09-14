<?php

namespace App\Services\Conversations;

use App\Domain\Conversations\ConversationStateMachine;
use App\Domain\Conversations\ConversationStatus;
use App\Domain\Conversations\LegacyConversationStatusMapper;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Tenancy\TenantContext;

final readonly class ConversationLifecycleService
{
    public function __construct(
        private TenantContext $tenantContext,
        private ConversationStateMachine $stateMachine,
        private LegacyConversationStatusMapper $mapper,
        private AuditTrailService $audit,
    ) {}

    public function transition(Conversation $conversation, ConversationStatus $to, ?User $actor = null): Conversation
    {
        $this->tenantContext->assertOrganization((int) $conversation->organization_id);
        $from = $conversation->canonicalStatus();
        $this->stateMachine->assertCanTransition($from, $to);
        $before = $conversation->only(['status', 'canonical_status', 'closed_by', 'closed_at', 'resolved_at']);
        $attributes = [
            'status' => $this->mapper->toLegacy($to),
            'canonical_status' => $to->value,
        ];

        if ($to === ConversationStatus::Resolved) {
            $attributes['resolved_at'] = now();
        }

        if ($to === ConversationStatus::Closed) {
            $attributes['closed_at'] = now();
            $attributes['closed_by'] = $actor?->id;
        } elseif ($from === ConversationStatus::Closed) {
            $attributes['closed_at'] = null;
            $attributes['closed_by'] = null;
        }

        $conversation->forceFill($attributes)->save();
        $this->audit->record('conversation.status_changed', $conversation, $before,
            $conversation->only(['status', 'canonical_status', 'closed_by', 'closed_at', 'resolved_at']), $actor);

        return $conversation;
    }
}
