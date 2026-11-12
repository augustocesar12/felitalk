<?php

namespace App\Services\Messaging;

enum GovernorReasonCode: string
{
    case PassThrough = 'pass_through';
    case GovernorDisabled = 'governor_disabled';
    case InternalErrorFailOpen = 'internal_error_fail_open';
    case ShadowWouldSuppress = 'shadow_would_suppress';
    case DuplicateWithinWindow = 'duplicate_within_window';
    case HumanPrecedence = 'human_precedence';
    case ConversationClosed = 'conversation_closed';
    case CooldownActive = 'cooldown_active';
}
