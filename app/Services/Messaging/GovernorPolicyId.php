<?php

namespace App\Services\Messaging;

enum GovernorPolicyId: string
{
    case HumanPrecedence = 'human_precedence';
    case DuplicateSuppression = 'duplicate_suppression';
    case Cooldown = 'cooldown';
    case AntiLoop = 'anti_loop';
}
