<?php

namespace App\Services\Messaging;

use LogicException;

final readonly class DispatchSafetyRevalidator
{
    public function __construct(
        private GovernorScopeResolver $scopes,
        private GovernorContextFactory $contexts,
        private HumanPrecedencePolicy $humanPrecedence,
        private DuplicateSuppressionPolicy $duplicates,
        private ContextualMessageIdentity $identities,
    ) {}

    public function evaluate(OutboundMessageIntent $intent): ?GovernorDecision
    {
        $scope = $this->scopes->resolve($intent);
        if (config('message_governor.enabled', false)
            && in_array($scope->resolutionStatus, ['invalid_configuration', 'read_failed', 'invalid_identity'], true)
            && ($this->humanPrecedence->appliesTo($intent) || $this->identities->forIntent($intent) !== null)) {
            throw new LogicException('Human precedence scope became unavailable before provider dispatch.');
        }
        $context = null;
        if ($scope->policyMode(GovernorPolicyId::HumanPrecedence) === GovernorMode::Enforce) {
            $context = $this->contexts->make($intent);
            if ($decision = $this->humanPrecedence->evaluate($intent, $context)) {
                return $decision;
            }
        }

        if ($scope->policyMode(GovernorPolicyId::DuplicateSuppression) === GovernorMode::Enforce
            && $this->identities->forIntent($intent) !== null) {
            return $this->duplicates->evaluateContext($intent, $context ?? $this->contexts->make($intent));
        }

        return null;
    }
}
