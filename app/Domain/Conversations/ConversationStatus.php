<?php

namespace App\Domain\Conversations;

enum ConversationStatus: string
{
    case New = 'new';
    case WaitingAgent = 'waiting_agent';
    case InService = 'in_service';
    case WaitingCustomer = 'waiting_customer';
    case WaitingInternal = 'waiting_internal';
    case Resolved = 'resolved';
    case Closed = 'closed';
}
