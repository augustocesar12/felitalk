<?php

namespace App\Services\Messaging;

interface GovernorPolicy
{
    public function evaluate(
        OutboundMessageIntent $intent,
        GovernorEvaluationContext $context,
    ): ?GovernorDecision;
}
