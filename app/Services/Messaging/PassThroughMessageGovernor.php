<?php

namespace App\Services\Messaging;

final class PassThroughMessageGovernor implements MessageGovernor
{
    public const POLICY_VERSION = 'v1-pass-through';

    public function evaluate(OutboundMessageIntent $intent): GovernorDecision
    {
        $reason = config('message_governor.enabled', false)
            ? GovernorReasonCode::PassThrough
            : GovernorReasonCode::GovernorDisabled;

        return GovernorDecision::allow($reason, self::POLICY_VERSION);
    }
}
