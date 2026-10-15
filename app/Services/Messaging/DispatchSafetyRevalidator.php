<?php

namespace App\Services\Messaging;

final readonly class DispatchSafetyRevalidator
{
    public function __construct(
        private GovernorScopeResolver $scopes,
        private GovernorContextFactory $contexts,
        private HumanPrecedencePolicy $humanPrecedence,
    ) {}

    public function evaluate(OutboundMessageIntent $intent): ?GovernorDecision
    {
        if ($this->scopes->resolve($intent)->policyMode(GovernorPolicyId::HumanPrecedence) !== GovernorMode::Enforce) {
            return null;
        }

        return $this->humanPrecedence->evaluate($intent, $this->contexts->make($intent));
    }
}
