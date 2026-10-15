<?php

namespace App\Services\Messaging;

enum ConversationCooldownKey: string
{
    case AutoReply = 'auto_reply';
    case InitialGreeting = 'initial_greeting';
    case DepartmentMenu = 'department_menu';
    case WaitingForAgent = 'waiting_for_agent';
    case HumanTransferNotice = 'human_transfer_notice';
}
