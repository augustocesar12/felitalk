<?php

namespace App\Services\Messaging;

final class DeterministicMessageGovernor implements MessageGovernor
{
    public const POLICY_VERSION = GovernorPolicyVersion::CURRENT;

    public function __construct(
        private readonly GovernorContextFactory $contexts,
        private readonly HumanPrecedencePolicy $humanPrecedence,
        private readonly DuplicateSuppressionPolicy $duplicates,
        private readonly ConversationCooldownPolicy $cooldowns,
    ) {}

    public function evaluate(OutboundMessageIntent $intent): GovernorDecision
    {
        if (! config('message_governor.enabled', false)
            && ! config('message_governor.shadow_enabled', false)) {
            return GovernorDecision::allow(
                GovernorReasonCode::GovernorDisabled,
                PassThroughMessageGovernor::POLICY_VERSION,
            );
        }

        $context = $this->contexts->make($intent);
        foreach ([$this->humanPrecedence, $this->duplicates, $this->cooldowns] as $policy) {
            $decision = $policy->evaluate($intent, $context);
            if ($decision !== null) {
                return $decision;
            }
        }

        return GovernorDecision::allow(
            GovernorReasonCode::PassThrough,
            GovernorPolicyVersion::CURRENT,
            $context->metadata,
        );
    }
}
