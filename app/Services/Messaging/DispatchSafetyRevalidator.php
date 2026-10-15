<?php

namespace App\Services\Messaging;

final readonly class DispatchSafetyRevalidator
{
    public function __construct(
        private GovernorContextFactory $contexts,
        private HumanPrecedencePolicy $humanPrecedence,
    ) {}

    public function evaluate(OutboundMessageIntent $intent): ?GovernorDecision
    {
        if (! config('message_governor.enabled', false)) {
            return null;
        }

        return $this->humanPrecedence->evaluate($intent, $this->contexts->make($intent));
    }
}
