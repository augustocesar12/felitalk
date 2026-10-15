<?php

namespace App\Services\Messaging;

use LogicException;

final readonly class DispatchSafetyRevalidator
{
    public function __construct(
        private GovernorScopeResolver $scopes,
        private GovernorContextFactory $contexts,
        private HumanPrecedencePolicy $humanPrecedence,
    ) {}

    public function evaluate(OutboundMessageIntent $intent): ?GovernorDecision
    {
        $scope = $this->scopes->resolve($intent);
        if (config('message_governor.enabled', false)
            && in_array($scope->resolutionStatus, ['invalid_configuration', 'read_failed', 'invalid_identity'], true)
            && $this->humanPrecedence->appliesTo($intent)) {
            throw new LogicException('Human precedence scope became unavailable before provider dispatch.');
        }
        if ($scope->policyMode(GovernorPolicyId::HumanPrecedence) !== GovernorMode::Enforce) {
            return null;
        }

        return $this->humanPrecedence->evaluate($intent, $this->contexts->make($intent));
    }
}
