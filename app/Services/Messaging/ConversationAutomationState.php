<?php

namespace App\Services\Messaging;

enum ConversationAutomationState: string
{
    case AutomationActive = 'automation_active';
    case HumanPending = 'human_pending';
    case HumanActive = 'human_active';
    case Closed = 'closed';
}
