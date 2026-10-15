<?php

namespace App\Services\Messaging;

enum GovernorDecisionType: string
{
    case Allow = 'allow';
    case Suppress = 'suppress';
}
