<?php

namespace App\Services\Messaging;

enum GovernorStatus: string
{
    case Pending = 'pending';
    case Allowed = 'allowed';
    case Suppressed = 'suppressed';
    case EvaluationFailed = 'evaluation_failed';
}
