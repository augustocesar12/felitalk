<?php

namespace App\Services\Messaging;

use App\Models\Conversation;
use LogicException;

final readonly class GovernorContextFactory
{
    public function __construct(private ConversationAutomationStateResolver $states) {}

    public function make(OutboundMessageIntent $intent): GovernorEvaluationContext
    {
        $conversation = Conversation::query()
            ->where('organization_id', $intent->organizationId)
            ->whereKey($intent->conversationId)
            ->first();

        if (! $conversation) {
            throw new LogicException('The Governor conversation does not belong to the message tenant.');
        }

        return new GovernorEvaluationContext($conversation, $this->states->resolve($conversation));
    }
}
