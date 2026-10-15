<?php

namespace App\Services\Messaging;

interface MessageGovernor
{
    public function evaluate(OutboundMessageIntent $intent): GovernorDecision;
}
