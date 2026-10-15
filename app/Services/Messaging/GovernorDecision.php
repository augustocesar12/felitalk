<?php

namespace App\Services\Messaging;

final readonly class GovernorDecision
{
    public function __construct(
        public GovernorDecisionType $type,
        public GovernorReasonCode $reason,
        public string $policyVersion,
        public array $metadata = [],
    ) {}

    public static function allow(GovernorReasonCode $reason, string $policyVersion, array $metadata = []): self
    {
        return new self(GovernorDecisionType::Allow, $reason, $policyVersion, $metadata);
    }

    public static function suppress(GovernorReasonCode $reason, string $policyVersion, array $metadata = []): self
    {
        return new self(GovernorDecisionType::Suppress, $reason, $policyVersion, $metadata);
    }
}
