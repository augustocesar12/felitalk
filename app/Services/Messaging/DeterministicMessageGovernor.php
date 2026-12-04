<?php

namespace App\Services\Messaging;

final class DeterministicMessageGovernor implements MessageGovernor
{
    public const POLICY_VERSION = GovernorPolicyVersion::CURRENT;

    public function __construct(
        private readonly GovernorScopeResolver $scopes,
        private readonly GovernorContextFactory $contexts,
        private readonly HumanPrecedencePolicy $humanPrecedence,
        private readonly DuplicateSuppressionPolicy $duplicates,
        private readonly ConversationCooldownPolicy $cooldowns,
        private readonly AntiLoopPolicy $antiLoop,
    ) {}

    public function evaluate(OutboundMessageIntent $intent): GovernorDecision
    {
        $scope = $this->scopes->resolve($intent);
        $resolution = ['governor_resolution' => $scope->metadata()];
        if (! $scope->hasActivePolicy()) {
            return GovernorDecision::allow(
                GovernorReasonCode::GovernorDisabled,
                PassThroughMessageGovernor::POLICY_VERSION,
                $resolution,
            );
        }

        $context = $this->contexts->make($intent);
        $shadowDecisions = [];
        foreach ([
            GovernorPolicyId::HumanPrecedence->value => $this->humanPrecedence,
            GovernorPolicyId::AntiLoop->value => $this->antiLoop,
            GovernorPolicyId::DuplicateSuppression->value => $this->duplicates,
            GovernorPolicyId::Cooldown->value => $this->cooldowns,
        ] as $policyId => $policy) {
            $mode = $scope->policyMode(GovernorPolicyId::from($policyId));
            if ($mode === GovernorMode::Off) {
                continue;
            }
            if ($policyId === GovernorPolicyId::DuplicateSuppression->value) {
                $context->duplicateMode = $mode;
            }
            $decision = $policy->evaluate($intent, $context);
            if ($decision !== null) {
                if ($mode === GovernorMode::Shadow) {
                    $context->metadata = array_merge($context->metadata, $decision->metadata);
                    $shadowDecisions[] = [
                        'policy' => $policyId,
                        'reason' => $decision->reason->value,
                        'policy_version' => $decision->policyVersion,
                    ];

                    continue;
                }

                return GovernorDecision::suppress(
                    $decision->reason,
                    $decision->policyVersion,
                    array_merge($context->metadata, $decision->metadata, $resolution, ['shadow_decisions' => $shadowDecisions]),
                );
            }
        }

        return GovernorDecision::allow(
            $shadowDecisions === [] ? GovernorReasonCode::PassThrough : GovernorReasonCode::ShadowWouldSuppress,
            GovernorPolicyVersion::CURRENT,
            array_merge($context->metadata, $resolution, ['shadow_decisions' => $shadowDecisions]),
        );
    }
}
