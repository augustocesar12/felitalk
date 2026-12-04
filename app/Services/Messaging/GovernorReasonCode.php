<?php

namespace App\Services\Messaging;

enum GovernorReasonCode: string
{
    case PassThrough = 'pass_through';
    case GovernorDisabled = 'governor_disabled';
    case InternalErrorFailOpen = 'internal_error_fail_open';
    case PolicyEvaluationFailed = 'policy_evaluation_failed';
    case PolicyEvaluationExhausted = 'policy_evaluation_exhausted';
    case ShadowEvaluationFailed = 'shadow_evaluation_failed';
    case ShadowWouldSuppress = 'shadow_would_suppress';
    case DuplicateWithinWindow = 'duplicate_within_window';
    case HumanPrecedence = 'human_precedence';
    case ConversationClosed = 'conversation_closed';
    case CooldownActive = 'cooldown_active';
    case ContextObsolete = 'context_obsolete';
    case AntiLoopDetected = 'anti_loop_detected';
    case AntiLoopPaused = 'anti_loop_paused';
}
