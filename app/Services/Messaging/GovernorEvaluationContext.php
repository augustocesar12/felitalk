<?php

namespace App\Services\Messaging;

use App\Models\Conversation;

final class GovernorEvaluationContext
{
    public function __construct(
        public Conversation $conversation,
        public ConversationAutomationState $automationState,
    ) {}

    public array $metadata = [];

    public ?GovernorMode $duplicateMode = null;
}
